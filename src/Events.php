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
	public static function fetchPosts(
		int $page,
		string $post_type,
		bool $force = false
	): void {
		$response = Posts::requestPosts($page, $post_type);

		if (!$response) {
			AutoCopy::logError('There was an issue with the response');
			return;
		}

		$posts = $response['posts'];

		self::schedulePostLoop($posts, $post_type, $force);
	}

	/**
	 * Schedule the posts per page to prevent timeouts
	 * $force copies posts again even if they have not changed on the source
	 */
	public static function schedulePosts(bool $force = false): void {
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

			self::schedulePostLoop($posts, $type, $force);

			// Schedule the additional requests
			for ($i = 2; $i < $page_count + 1; $i++) {
				as_schedule_single_action(
					time(),
					'auto_copy_posts_fetch_posts',
					[
						'page' => $i,
						'post_type' => $type,
						'force' => $force,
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
		?string $post_type = null,
		bool $force = false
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
			$post['force_sync'] = $force;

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

		$mutated_id = AutoCopy::mutatePostId((int) $post['id']);

		if (empty($mutated_id)) {
			AutoCopy::logError('No site url set when creating post');
			return;
		}

		// Check to see if post has been created
		// Only look up this post's ids, not every copied post
		$legacy_id = AutoCopy::legacyPostId((int) $post['id']);
		$existing_posts = self::findExistingPosts([$mutated_id, $legacy_id]);
		$local_post = !empty($existing_posts[$mutated_id])
			? $existing_posts[$mutated_id]
			: false;

		// Nothing changed on the source since the last copy, so skip all the work.
		// Posts matched by the old style id are not skipped, they need the new id saved
		if (
			$local_post &&
			empty($post['force_sync']) &&
			self::isUnchanged((int) $local_post, (string) ($post['modified_gmt'] ?? ''))
		) {
			delete_transient($transient);
			return;
		}

		// Posts copied by older versions have the old style id, adopt them
		// (the new id is saved with the update) if they came from this site
		if (!$local_post) {
			$legacy_post = !empty($existing_posts[$legacy_id])
				? (int) $existing_posts[$legacy_id]
				: 0;

			if ($legacy_post && self::postCameFromSite($legacy_post)) {
				$local_post = $legacy_post;
			}
		}

		// Plugin custom meta
		$meta['auto_copy_posts_original_id'] = $mutated_id;
		$meta['auto_copy_posts_original_modification_date'] =
			$post['modified_gmt'];
		$meta['auto_copy_posts_original_url'] = $post['link'];
		$meta['auto_copy_posts_last_synced_date_gtm'] = Carbon::now('UTC');

		// Setup the terms, keyed by taxonomy
		$term_ids = Terms::collect(
			$post,
			$local_post_type_single,
			$local_post_type_plural,
		);

		// Add to local category is specified
		$local_category = AutoCopy::findCategoryFieldByPostType($post['type']);
		if (!empty($local_category)) {
			$local_category_id = self::createOrFindTerm('category', $local_category);

			if ($local_category_id) {
				$term_ids['category'][] = $local_category_id;
			}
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
			: self::trimExcerpt((string) $content);

		// If the post already exists and this an update, keep local term additions
		if ($local_post) {
			$term_ids = Terms::mergeLocal(
				$term_ids,
				(int) $local_post,
				$local_post_type_single,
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

		Terms::apply($post_id, $local_post_type_single, $term_ids);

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
					// Without an encoding hint libxml reads UTF-8 as latin-1 and
					// non-ASCII urls no longer match the content
					$doc->loadHTML('<?xml encoding="UTF-8">' . $content);
					$images = $doc->getElementsByTagName('img');
				} catch (\Throwable $e) {
					AutoCopy::logError($e->getMessage());
				}

				libxml_use_internal_errors($previous_libxml);
			}

			// Loop thru images and only grab the ones that are local, both the
			// src and every url in the srcset (or the remote sizes would stay)
			$old_images = [];
			if (!empty($images)) {
				foreach ($images as $image) {
					$candidates = [$image->getAttribute('src')];

					foreach (explode(',', $image->getAttribute('srcset')) as $entry) {
						$parts = preg_split('/\s+/', trim($entry));
						$candidates[] = $parts[0] ?? '';
					}

					foreach ($candidates as $source) {
						// Only images hosted on the source site (or relative urls)
						if (self::isSourceImage($source, $site_url)) {
							$old_images[$source] = $source;
						}
					}
				}
			}

			// Download each image and store the URL
			$replacements = [];
			foreach ($old_images as $image) {
				try {
					// Relative urls need the source site in front to be downloaded
					$absolute_image = self::absoluteImageUrl($image, $site_origin);

					// Check if image exists already, upload if not
					$image_url = self::duplicateCheck($post_id, $absolute_image, 'src');

					if (!empty($image_url)) {
						$replacements[$image] = $image_url;
					}
				} catch (\Throwable $e) {
					AutoCopy::logError($e->getMessage());
				}
			}

			// Replace each instance in the post with the new URL, strtr tries the
			// longest url first so one that starts another is not cut short
			if (!empty($replacements)) {
				$content = strtr($content, $replacements);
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
	 * Plain text excerpt from the content when the remote post has none
	 * wp_trim_excerpt() returns its argument untouched, so it cannot be used here
	 */
	public static function trimExcerpt(string $content): string {
		$text = wp_strip_all_tags(strip_shortcodes($content));
		$length = (int) apply_filters('excerpt_length', 55);

		return wp_trim_words($text, $length, '…');
	}

	/**
	 * Has the post not changed on the source since it was last copied?
	 * Use the auto_copy_posts_skip_unchanged filter to always copy everything,
	 * for example after changing settings that affect how posts are copied
	 */
	public static function isUnchanged(int $post_id, string $modified_gmt): bool {
		if ($modified_gmt === '' || get_post_status($post_id) === 'trash') {
			return false;
		}

		$stored = get_post_meta(
			$post_id,
			'auto_copy_posts_original_modification_date',
			true,
		);

		return $stored === $modified_gmt &&
			(bool) apply_filters('auto_copy_posts_skip_unchanged', true, $post_id);
	}

	/**
	 * Was a copied post's original url on the site currently being copied from?
	 */
	public static function postCameFromSite(int $post_id): bool {
		$original_url = get_post_meta($post_id, 'auto_copy_posts_original_url', true);

		return is_string($original_url) &&
			$original_url !== '' &&
			self::isSourceImage($original_url, AutoCopy::siteHost());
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

		// Create taxonomy, names are lowercase keys of 32 characters at most
		$name = sanitize_key($name);

		if ($name === '' || strlen($name) > 32) {
			AutoCopy::logError('Invalid taxonomy name ' . $name);
			return '';
		}

		if (taxonomy_exists($name)) {
			return $name;
		}

		$args = [
			'name' => $name,
			'post_type_single' => $post_type_single,
			'post_type_plural' => $post_type_plural,
		];

		register_taxonomy(
			$name,
			[$post_type_single],
			AutoCopy::taxonomyArgs($name),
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
	 * Create or find a term, returns its term_id (0 if it could not be created)
	 */
	public static function createOrFindTerm(
		string $term,
		string $name,
		?string $slug = null
	): int {
		$existing_term = term_exists($name, $term);

		if ($existing_term) {
			return (int) $existing_term['term_id'];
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
					return (int) $existing->term_id;
				}
			}

			AutoCopy::logError(
				'Could not create term ' . $name . ', ' . $inserted->get_error_message(),
			);

			return 0;
		}

		return (int) $inserted['term_id'];
	}

	/**
	 * Download the featured image and set it as featured image on the new post
	 */
	public static function setFeaturedImage(
		int $post_id,
		string $featured_image_url,
		?string $description = null
	): void {
		try {
			// Check if image exists already, upload if not
			$featured_image_asset = (int) self::duplicateCheck(
				$post_id,
				$featured_image_url,
				'id',
			);

			set_post_thumbnail($post_id, $featured_image_asset);

			// Keep the remote alt text, but never overwrite one edited locally
			if (
				!empty($description) &&
				empty(get_post_meta($featured_image_asset, '_wp_attachment_image_alt', true))
			) {
				update_post_meta(
					$featured_image_asset,
					'_wp_attachment_image_alt',
					sanitize_text_field($description),
				);
			}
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
	public static function findExistingPosts(array $original_ids = []): array {
		global $wpdb;

		// Passing ids limits the query to them, with none it returns every copied post
		$original_ids = array_values(array_filter($original_ids));
		$id_filter = '';
		$args = ['auto_copy_posts_original_id'];

		if (!empty($original_ids)) {
			$id_filter =
				'AND meta_value IN (' .
				implode(', ', array_fill(0, count($original_ids), '%s')) .
				')';
			$args = array_merge($args, $original_ids);
		}

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"
SELECT post_id, meta_value
FROM {$wpdb->prefix}postmeta
WHERE meta_key = %s {$id_filter}
",
				...$args,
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

		// Someone asked for this post, so copy it even if it has not changed
		self::schedulePostLoop($posts, $post_type, true);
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
