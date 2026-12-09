<?php

namespace Nickstewart\AutoCopy;

if (!defined('ABSPATH')) {
	exit();
}

use Nickstewart\AutoCopy\AutoCopy;
use Nickstewart\AutoCopy\Posts;

use Carbon\Carbon;
use Illuminate\Support\Str;

class Events {
	const ALLOWED_POST_STATUSES = ['publish', 'draft', 'pending', 'private', 'future'];

	/**
	 * Plain text title: strip tags, decode entities, strip again so
	 * encoded markup (&lt;script&gt;) cannot come back as real markup
	 */
	public static function sanitizeTitle(string $title): string {
		$title = html_entity_decode(wp_strip_all_tags($title));

		return trim(wp_strip_all_tags($title));
	}

	/**
	 * Only statuses we expect, anything else is saved as a draft
	 */
	public static function sanitizeStatus(mixed $status): string {
		return is_string($status) &&
			in_array($status, self::ALLOWED_POST_STATUSES, true)
			? $status
			: 'draft';
	}

	/**
	 * Drop remote meta that should never be written locally: protected keys
	 * (leading underscore, like _wp_page_template or _thumbnail_id), the
	 * plugin's own keys and anything without a plain string key
	 */
	public static function sanitizeMeta(array $meta): array {
		$clean = [];

		foreach ($meta as $key => $value) {
			if (
				!is_string($key) ||
				$key === '' ||
				is_protected_meta($key, 'post') ||
				str_starts_with($key, 'auto_copy_posts_')
			) {
				continue;
			}

			$clean[$key] = $value;
		}

		return apply_filters('auto_copy_posts_meta', $clean);
	}

	/**
	 * Fetch each set of posts and schedule each one
	 */
	public static function fetchPosts(int $page, string $post_type): void {
		$response = Posts::requestPosts($page, $post_type);

		if (!$response) {
			AutoCopy::logError('There was an issue with the response');
			return;
		}

		$posts = $response['posts'];

		self::schedulePostLoop($posts, $post_type);
	}

	/**
	 * Schedule the posts per page to prevent timeouts
	 */
	public static function schedulePosts(): void {
		$post_types = AutoCopy::possibleExternalPostTypes();

		if (empty($post_types)) {
			return;
		}

		foreach ($post_types as $type) {
			$response = Posts::requestPosts(1, $type);

			if (!$response) {
				continue;
			}

			$page_count = $response['page_count'];
			$posts = $response['posts'];

			self::schedulePostLoop($posts, $type);

			// Schedule the additional requests
			for ($i = 2; $i < $page_count + 1; $i++) {
				as_schedule_single_action(
					time(),
					'auto_copy_posts_fetch_posts',
					[
						'page' => $i,
						'post_type' => $type,
					],
					'auto_copy_posts_fetch',
				);
			}
		}
	}

	/**
	 * Schedule the main sync to run on a cron like schedule
	 */
	public static function scheduleSync(): void {
		// The recurring job is stored under the same hook it runs
		$scheduled_jobs = as_get_scheduled_actions([
			'hook' => 'auto_copy_posts_sync',
			'group' => 'auto_copy_posts_daily_sync',
			'status' => \ActionScheduler_Store::STATUS_PENDING,
			'per_page' => -1,
		]);

		$schedule = apply_filters(
			'auto_copy_posts_sync_schedule',
			AutoCopy::pluginSetting('auto_copy_posts_sync_schedule'),
		);
		$schedule = preg_replace('/\s+/', ' ', trim((string) $schedule));

		// Exactly one pending job with the current schedule means nothing to do
		if (
			count($scheduled_jobs) === 1 &&
			self::jobRecurrence(reset($scheduled_jobs)) === $schedule
		) {
			return;
		}

		// The schedule changed (or there are stray duplicates), start clean
		if (!empty($scheduled_jobs)) {
			as_unschedule_all_actions(
				'auto_copy_posts_sync',
				[],
				'auto_copy_posts_daily_sync',
			);
		}

		try {
			as_schedule_cron_action(
				time(),
				$schedule,
				'auto_copy_posts_sync',
				[],
				'auto_copy_posts_daily_sync',
				true,
				10,
			);
		} catch (\Throwable $e) {
			AutoCopy::logError('Could not schedule the sync: ' . $e->getMessage());
		}
	}

	/**
	 * The cron expression a scheduled job runs on, empty if it is not a cron job
	 */
	private static function jobRecurrence(\ActionScheduler_Action $action): string {
		$job_schedule = $action->get_schedule();

		if (!method_exists($job_schedule, 'get_recurrence')) {
			return '';
		}

		return preg_replace(
			'/\s+/',
			' ',
			trim((string) $job_schedule->get_recurrence()),
		);
	}

	/**
	 * Loop thru the posts array and schedule the post creation
	 */
	public static function schedulePostLoop(
		array|null $posts,
		?string $post_type = null
	): void {
		if (empty($posts)) {
			AutoCopy::logError('There were no posts for ' . $post_type);
			return;
		}

		// The remote plural post type the posts came from, used to find the local type
		$post_type = !empty($post_type)
			? $post_type
			: AutoCopy::DEFAULT_POST_TYPE_PLURAL;

		foreach ($posts as $post) {
			$post['post_type_plural'] = $post_type;

			// Post data is too large to pass to action, so we will store it temporarliy to pass and then delete
			$transient = AutoCopy::postTransient($post, true);

			as_schedule_single_action(
				time(),
				'auto_copy_posts_create_post',
				[
					'transient' => $transient,
				],
				'auto_copy_posts_create',
			);
		}
	}

	/**
	 * Create or update post
	 */
	public static function createPost(string $transient): void {
		$post_transient = get_transient($transient);

		if (empty($post_transient)) {
			AutoCopy::logError(
				'Could not fetch post transient - ' . $transient,
			);

			// Todo - Send it back instead of just failing

			return;
		}

		$post = json_decode($post_transient, true);
		$post_type_plural = $post['post_type_plural'];
		$local_post_type_single = AutoCopy::pluralToLocalSinglePostType(
			$post_type_plural,
		);
		$local_post_type_plural = AutoCopy::pluralToLocalPLuralPostType(
			$post_type_plural,
		);

		$skip_post = apply_filters(
			'auto_copy_posts_post_title_matching',
			AutoCopy::pluginSetting('auto_copy_posts_post_title_matching'),
		);

		$title = self::sanitizeTitle($post['title']['rendered']);

		if ($skip_post) {
			// Check if a post already exists with the same title. The encoding of
			// quotes gets weird, so also try the title with straight and curly quotes
			$straight_title = str_replace(['`', '’', '‘'], "'", $title);
			$curly_title = str_replace("'", '’', $straight_title);

			$post_exists = false;
			foreach (array_unique([$title, $straight_title, $curly_title]) as $variant) {
				$post_exists = \post_exists(
					$variant,
					false,
					false,
					$local_post_type_single,
					false,
				);

				if ($post_exists) {
					break;
				}
			}

			if ($post_exists) {
				delete_transient($transient);
				return;
			}
		}

		$featured_image_url = null;
		$featured_image_alt_text = null;
		if (!empty($post['_embedded']['wp:featuredmedia'][0]['source_url'])) {
			$featured_image_url =
				$post['_embedded']['wp:featuredmedia'][0]['source_url'] ?: '';
			$featured_image_alt_text =
				$post['_embedded']['wp:featuredmedia'][0]['alt_text'] ?: '';
		}

		// Check if featured image could live elsewhere
		// Maybe refactor into a job since its an additional outside request
		$featured_image_elsehwere = AutoCopy::findFeaturedImageFieldByPostType(
			$post['type'],
		);
		if ($featured_image_elsehwere) {
			$attachment = !empty($post['acf'][$featured_image_elsehwere])
				? $post['acf'][$featured_image_elsehwere]
				: false;

			// Fetch the source if its an attachment ID
			if (is_int($attachment)) {
				$featured_image_url = Posts::requestMediaAttachment(
					$attachment,
					$post['id'],
				);
			} elseif (is_array($attachment) && !empty($attachment['url'])) {
				// ACF image fields can return the full image array
				$featured_image_url = $attachment['url'];
			} elseif (is_string($attachment) && $attachment !== '') {
				$featured_image_url = $attachment;
			} else {
				AutoCopy::logError(
					'Could not find featured image, post ' . $title,
				);
			}
		}

		// Meta from the post
		$meta = !empty($post['meta']) ? $post['meta'] : [];

		// Add any visible ACF fields to the post meta
		$acf_fields = !empty($post['acf']) ? $post['acf'] : [];
		$meta = self::sanitizeMeta(array_merge($meta, $acf_fields));

		$mutated_id = AutoCopy::mutatePostId($post['id']);

		// Plugin custom meta
		$meta['auto_copy_posts_original_id'] = $mutated_id;
		$meta['auto_copy_posts_original_modification_date'] =
			$post['modified_gmt'];
		$meta['auto_copy_posts_original_url'] = $post['link'];
		$meta['auto_copy_posts_last_synced_date_gtm'] = Carbon::now('UTC');

		// Setup the terms
		$category_ids = [];
		$tag_ids = [];
		$taxonomy_ids = [];
		if (!empty($post['_embedded']['wp:term'])) {
			$terms_parent = $post['_embedded']['wp:term'];

			if (!empty($terms_parent)) {
				foreach ($terms_parent as $terms) {
					foreach ($terms as $term) {
						if (empty($term['name'])) {
							continue;
						}

						if ($term['taxonomy'] == 'category') {
							$category_ids[] = self::createOrFindTerm(
								'category',
								$term['name'],
								$term['slug'],
							);
						} elseif ($term['taxonomy'] == 'post_tag') {
							$tag_ids[] = self::createOrFindTerm(
								'post_tag',
								$term['name'],
								$term['slug'],
							);
						} else {
							// Create or find taxonomy
							$taxonomy = self::createOrFindTaxonomy(
								$term['taxonomy'],
								$local_post_type_single,
								$local_post_type_plural,
							);

							// Insert taxonomy terms
							$term_taxonomy_id = self::createOrFindTerm(
								$taxonomy,
								$term['name'],
								$term['slug'],
							);

							$taxonomy_ids[$taxonomy] = [$term_taxonomy_id];
						}
					}
				}
			}
		}

		// Terms that could not be created come back as 0
		$category_ids = array_values(array_filter($category_ids));
		$tag_ids = array_values(array_filter($tag_ids));
		$taxonomy_ids = array_filter(
			array_map('array_filter', $taxonomy_ids),
		);

		// Add to local category is specified
		$local_category = AutoCopy::findCategoryFieldByPostType($post['type']);
		if (!empty($local_category)) {
			$category_ids[] = self::createOrFindTerm(
				'category',
				$local_category,
			);
		}

		// Grab where the content field lives, either as content or in ACF
		$content_field = AutoCopy::findContentFieldByPostType($post['type']);
		if (!empty($content_field)) {
			$content = !empty($post['acf'][$content_field])
				? $post['acf'][$content_field]
				: '';
		} else {
			$content = $post['content']['rendered'];
		}

		$author_slug = !empty($post['_embedded']['author'][0]['slug'])
			? $post['_embedded']['author'][0]['slug']
			: false;
		$author = self::createOrFindAuthor($author_slug);

		$excerpt = !empty($post['excerpt']['rendered'])
			? $post['excerpt']['rendered']
			: wp_trim_excerpt($content);

		// Check to see if post has been created
		$existing_posts = self::findExistingPosts();
		$local_post = !empty($existing_posts[$mutated_id])
			? $existing_posts[$mutated_id]
			: false;

		// If the post already exists and this an update, get any local additions to cat/tag/tax
		// Not a fan of this since it should be a clean copy/update, but was a requested use case
		if ($local_post) {
			// Categories
			$local_categories = get_the_category($local_post);
			if (!empty($local_categories)) {
				$local_category_ids = array_map(function ($category) {
					return $category->term_id;
				}, $local_categories);

				$category_ids = array_unique(
					array_merge($category_ids, $local_category_ids),
				);
			}

			// Tags
			$local_terms = get_the_terms($local_post, 'post_tag');
			if (!empty($local_terms)) {
				$local_terms_ids = array_map(function ($term) {
					return $term->term_id;
				}, $local_terms);

				$tag_ids = array_unique(
					array_merge($tag_ids, $local_terms_ids),
				);
			}

			// Terms
			$local_taxonomies = get_object_taxonomies($local_post_type_single);
			$local_taxonomy_term_ids = [];
			foreach ($local_taxonomies as $taxonomy) {
				if ($taxonomy == 'post_tag') {
					continue;
				}

				$terms = get_the_terms($local_post, $taxonomy);

				if (is_array($terms) && count($terms) > 0) {
					$local_taxonomy_term_ids = array_map(function ($term) {
						return $term->term_id;
					}, $terms);
				}
			}

			$local_taxonomy_term_ids = array_filter($local_taxonomy_term_ids);
			$taxonomy_ids = array_unique(
				array_merge($taxonomy_ids, $local_taxonomy_term_ids),
			);
		}

		// Setup post attributes
		$data = [
			'post_title' => $title,
			'post_excerpt' => $excerpt,
			'post_date' => $post['date'],
			'post_date_gmt' => $post['date_gmt'],
			'meta_input' => $meta,
			'post_content' => $content,
			'post_status' => self::sanitizeStatus($post['status'] ?? null),
			'post_author' => $author,
			'post_type' => $local_post_type_single,
			'post_category' => $category_ids,
			'tags_input' => $tag_ids,
			'tax_input' => $taxonomy_ids,
		];

		delete_transient($transient);

		// Update or create
		if ($local_post) {
			$data['ID'] = $local_post;
			$post_id = wp_update_post($data, true);
		} else {
			$post_id = wp_insert_post($data, true);
		}

		// Both return a WP_Error (or 0) on failure, nothing below works without a post
		if (is_wp_error($post_id) || empty($post_id)) {
			AutoCopy::logError(
				'Error saving post ' .
					$title .
					', ' .
					(is_wp_error($post_id) ? $post_id->get_error_message() : 'no post id'),
			);
			return;
		}

		if (!empty($featured_image_url)) {
			self::setFeaturedImage(
				$post_id,
				$featured_image_url,
				$featured_image_alt_text,
			);
		}

		$download_images = apply_filters(
			'auto_copy_posts_post_images',
			AutoCopy::pluginSetting('auto_copy_posts_post_images'),
		);

		$site_url = apply_filters(
			'auto_copy_posts_site_url',
			AutoCopy::pluginSetting('auto_copy_posts_site_url'),
		);

		if (empty($site_url)) {
			AutoCopy::logError('No site url set when creating post');
			return;
		}

		$site_origin = AutoCopy::siteOrigin((string) $site_url);
		$site_url = self::normalizeHost((string) parse_url($site_url, PHP_URL_HOST));

		if (empty($site_url)) {
			AutoCopy::logError('Could not read the host from the site url');
			return;
		}

		if ($download_images) {
			// Find images, empty content makes loadHTML throw a ValueError
			$images = [];
			if (trim((string) $content) !== '') {
				$previous_libxml = libxml_use_internal_errors(true);

				try {
					$doc = new \DOMDocument();
					$doc->loadHTML($content);
					$images = $doc->getElementsByTagName('img');
				} catch (\Throwable $e) {
					AutoCopy::logError($e->getMessage());
				}

				libxml_use_internal_errors($previous_libxml);
			}

			// Loop thru images and only grab the ones that are local
			$old_images = [];
			if (!empty($images)) {
				foreach ($images as $image) {
					$source = $image->getAttribute('src');

					// Only images hosted on the source site (or relative urls)
					if (self::isSourceImage($source, $site_url)) {
						// Create a random key
						$key = Str::random(16);
						if (!empty($old_images[$key])) {
							$key = Str::random(16);
						}

						$old_images[$key] = $source;
					}
				}
			}

			// Download each image and store the URL
			$new_images = [];
			if (!empty($old_images)) {
				foreach ($old_images as $key => $image) {
					try {
						// Relative urls need the source site in front to be downloaded
						$absolute_image = self::absoluteImageUrl($image, $site_origin);

						// Check if image exists already, upload if not
						$image_url = self::duplicateCheck(
							$post_id,
							$absolute_image,
							'src',
						);

						$new_images[$key] = $image_url;
					} catch (\Throwable $e) {
						AutoCopy::logError($e->getMessage());
					}
				}
			}

			// Replace each instance in the post with the new URL
			foreach ($old_images as $key => $image) {
				if (!empty($new_images[$key])) {
					$content = str_replace($image, $new_images[$key], $content);
				}
			}

			// Update only the content, $data has no ID when the post was just created
			$updated = wp_update_post(
				['ID' => $post_id, 'post_content' => $content],
				true,
			);

			if (is_wp_error($updated)) {
				AutoCopy::logError($updated->get_error_message());
			}
		}
	}

	/**
	 * Turn a relative or protocol relative image url into an absolute one
	 */
	public static function absoluteImageUrl(string $source, string $origin): string {
		if (str_starts_with($source, '//')) {
			return (parse_url($origin, PHP_URL_SCHEME) ?: 'https') . ':' . $source;
		}

		if (!empty(parse_url($source, PHP_URL_HOST)) || empty($origin)) {
			return $source;
		}

		return $origin . '/' . ltrim($source, '/');
	}

	/**
	 * Lowercase a host and drop a leading www.
	 */
	public static function normalizeHost(string $host): string {
		return (string) preg_replace('/^www\\./', '', strtolower(trim($host)));
	}

	/**
	 * Is the image on the source site? Relative urls count, and so does the
	 * site's own host or one of its subdomains. A host that merely contains
	 * the site name somewhere in the url does not.
	 */
	public static function isSourceImage(string $source, string $site_host): bool {
		if (empty($source) || empty($site_host)) {
			return false;
		}

		$scheme = parse_url($source, PHP_URL_SCHEME);
		$host = parse_url($source, PHP_URL_HOST);

		// Relative url
		if (empty($host)) {
			return empty($scheme);
		}

		$host = self::normalizeHost($host);

		return $host === $site_host ||
			str_ends_with($host, '.' . $site_host);
	}

	/**
	 * Create or find a taxonomy
	 */
	public static function createOrFindTaxonomy(
		string $name,
		string $post_type_single,
		string $post_type_plural
	): string {
		if (taxonomy_exists($name)) {
			return $name;
		}

		// Create taxonomy
		$args = [
			'name' => $name,
			'post_type_single' => $post_type_single,
			'post_type_plural' => $post_type_plural,
		];

		register_taxonomy(
			$args['name'],
			$args['post_type_plural'],
			$args['args'],
		);

		// Store in the database so it stays registered
		$registered_taxonomies = get_option(
			'auto_copy_posts_registered_taxonomies',
			[],
		);

		$registered_taxonomies[] = $args;

		update_option(
			'auto_copy_posts_registered_taxonomies',
			$registered_taxonomies,
		);

		return $name;
	}

	/**
	 * Create or find a term
	 */
	public static function createOrFindTerm(
		string $term,
		string $name,
		string $slug = null
	): int {
		$existing_term = term_exists($name, $term);

		if ($existing_term) {
			return (int) $existing_term['term_taxonomy_id'];
		}

		$inserted = wp_insert_term($name, $term, [
			'slug' => $slug,
		]);

		if (is_wp_error($inserted)) {
			// A term with the same slug can already exist under a different name
			$existing_id = $inserted->get_error_data('term_exists');

			if (!empty($existing_id) && is_numeric($existing_id)) {
				$existing = get_term((int) $existing_id, $term);

				if ($existing && !is_wp_error($existing)) {
					return (int) $existing->term_taxonomy_id;
				}
			}

			AutoCopy::logError(
				'Could not create term ' . $name . ', ' . $inserted->get_error_message(),
			);

			return 0;
		}

		return (int) $inserted['term_taxonomy_id'];
	}

	/**
	 * Download the featured image and set it as featured image on the new post
	 */
	public static function setFeaturedImage(
		int $post_id,
		string $featured_image_url,
		string $description = null
	): void {
		try {
			// Check if image exists already, upload if not
			$featured_image_asset = self::duplicateCheck(
				$post_id,
				$featured_image_url,
				'id',
			);

			set_post_thumbnail($post_id, $featured_image_asset);
		} catch (\Throwable $e) {
			AutoCopy::logError($e->getMessage());
		}
	}

	/**
	 * Look for the author locally by slug, if found return it, if not return the default
	 */
	public static function createOrFindAuthor(string|bool $slug): int {
		$author_id = apply_filters(
			'auto_copy_posts_author_id',
			AutoCopy::pluginSetting('auto_copy_posts_author_id'),
		);

		if (!$slug) {
			return $author_id;
		}

		$user = get_user_by('slug', $slug);

		if ($user) {
			return $user->ID;
		}

		return $author_id;
	}

	/**
	 * Delete duplicate images
	 */
	public static function duplicateCheck(
		$post_id,
		$image_url,
		$return
	): int|string {
		global $wpdb;

		$return_type = $return == 'id' ? 'id' : 'src';

		$existing_assets = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id FROM $wpdb->postmeta WHERE meta_key='_source_url' AND meta_value='%s' ORDER BY meta_id ASC;",
				$image_url,
			),
		);

		if (count($existing_assets) > 0) {
			// Delete duplicates
			$delete_duplicate_images = apply_filters(
				'auto_copy_posts_delete_duplicate_images',
				AutoCopy::pluginSetting(
					'auto_copy_posts_delete_duplicate_images',
				),
			);

			// Always grab the first item
			$image_id = reset($existing_assets)->post_id;

			if ($delete_duplicate_images && count($existing_assets) > 1) {
				// Remove the first item and then delete the rest
				array_shift($existing_assets);

				foreach ($existing_assets as $existing_asset) {
					// Never delete a copy something is still using
					if (self::isAttachmentInUse((int) $existing_asset->post_id)) {
						continue;
					}

					wp_delete_attachment($existing_asset->post_id, true);
				}
			}

			$image =
				$return_type == 'src'
					? wp_get_attachment_url($image_id)
					: $image_id;
		} else {
			$image = media_sideload_image(
				$image_url,
				$post_id,
				'',
				$return_type,
			);
		}

		// media_sideload_image returns a WP_Error instead of throwing, and
		// wp_get_attachment_url returns false for a missing file
		if (is_wp_error($image)) {
			throw new \Exception(
				'Could not download image ' . $image_url . ', ' . $image->get_error_message(),
			);
		}

		if (empty($image)) {
			throw new \Exception('No image found for ' . $image_url);
		}

		return $image;
	}

	/**
	 * Is the attachment a featured image, or referenced in any post content?
	 * Deleting one that is would leave a broken image behind
	 */
	public static function isAttachmentInUse(int $attachment_id): bool {
		global $wpdb;

		$featured = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s LIMIT 1",
				(string) $attachment_id,
			),
		);

		if (!empty($featured)) {
			return true;
		}

		// Classic editor class, block editor attributes and the file url itself
		$patterns = [
			'%wp-image-' . $attachment_id . '"%',
			'%wp-image-' . $attachment_id . ' %',
			'%"id":' . $attachment_id . ',%',
			'%"id":' . $attachment_id . '}%',
		];

		$url = wp_get_attachment_url($attachment_id);
		if (!empty($url)) {
			$patterns[] = '%' . $wpdb->esc_like($url) . '%';
		}

		foreach ($patterns as $pattern) {
			$used = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_type NOT IN ('revision', 'attachment') AND post_status NOT IN ('trash', 'auto-draft') AND post_content LIKE %s LIMIT 1",
					$pattern,
				),
			);

			if (!empty($used)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Find existing copied posts
	 */
	public static function findExistingPosts(): array {
		global $wpdb;

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"
SELECT post_id, meta_value
FROM {$wpdb->prefix}postmeta
WHERE meta_key = %s
",
				'auto_copy_posts_original_id',
			),
		);

		$data = [];

		if (!empty($results)) {
			foreach ($results as $result) {
				$data[$result->meta_value] = $result->post_id;
			}
		}

		return $data;
	}

	/**
	 * Sync a single post
	 */
	public static function syncPost(int $post_id): void {
		$post_type = AutoCopy::localSingleToPluralPostType(
			(string) get_post_type($post_id),
		);

		$posts = Posts::requestPost($post_id, $post_type);

		if (empty($posts)) {
			return;
		}

		self::schedulePostLoop($posts, $post_type);
	}

	/**
	 * Delete all synced posts
	 */
	public static function deletePosts(): void {
		global $wpdb;

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"
SELECT post_id, meta_value
FROM {$wpdb->prefix}postmeta
WHERE meta_key = %s
",
				'auto_copy_posts_original_id',
			),
		);

		if (!empty($results)) {
			foreach ($results as $result) {
				as_schedule_single_action(
					time(),
					'auto_copy_posts_delete_post',
					[
						'post_id' => $result->post_id,
					],
					'auto_copy_posts_delete',
				);
			}
		}
	}

	public static function deletePost(int $post_id): void {
		wp_delete_post($post_id, true);
	}
}
