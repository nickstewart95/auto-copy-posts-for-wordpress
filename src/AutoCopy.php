<?php

namespace Nickstewart\AutoCopy;

if (!defined('ABSPATH')) {
	exit();
}

use Nickstewart\AutoCopy\Events;

use Carbon\Carbon;
use Jenssegers\Blade\Blade;

define('AUTO_COPY_POSTS_VERSION', '1.9.2');
define('AUTO_COPY_POSTS_FILE', __FILE__);

class AutoCopy {
	private static $instance = null;

	const DEFAULT_SYNC_SCHEDULE = '0 4,14 * * *';
	const DEFAULT_SITE_URL = '';
	const DEFAULT_POSTS_PER_PAGE = 10;
	const DEFAULT_POSTS_AUTHOR_ID = 1;
	const DEFAULT_POST_TYPE_SINGLE = 'post';
	const DEFAULT_POST_TYPE_PLURAL = 'posts';
	const DEFAULT_LOG_ERRORS = 'true';
	const DEFAULT_COPY_POST_IMAGES = 'false';
	const DEFAULT_POST_TITLE_MATCHING = 'false';
	const DEFAULT_DELETE_DUPLICATE_IMAGES = 'false';

	const LOG_MAX_BYTES = 1048576;

	/**
	 * Class instance
	 */
	public static function getInstance() {
		if (null === self::$instance) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Call the init the actions, filters, and events
	 */
	public function setup(): void {
		add_action('init', [$this, 'initActions']);
		add_action('init', [$this, 'initFilters']);
		add_action('admin_init', [$this, 'initSettings']);
		add_action('init', [$this, 'initTaxonomy']);
		add_action('init', [$this, 'initPostTypes']);
		add_action('action_scheduler_init', [Events::class, 'scheduleSync']);
	}

	/**
	 * Deletes plugin data on uninstall
	 * Doesn't delete auto_copy_posts_registered_taxonomies, the synced posts and
	 * their terms stay, and removing it would unregister the taxonomies they use
	 */
	public function delete(): void {
		global $wpdb;

		// Settings
		foreach (self::pluginSettingFields() as $field) {
			delete_option($field['name']);
		}

		// Post type settings, there is one set per post type group
		$option_names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->prefix}options WHERE option_name LIKE %s",
				$wpdb->esc_like('auto_copy_posts_custom_post_type_') . '%',
			),
		);

		foreach ($option_names as $option_name) {
			delete_option($option_name);
		}

		// Post data waiting in transients (the timeout rows go with them)
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}options WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like('_transient_auto_copy_posts_temp_') . '%',
				$wpdb->esc_like('_transient_timeout_auto_copy_posts_temp_') . '%',
			),
		);

		self::deleteScheduledActions();
		self::deleteUploadsDirectory('auto-copy-posts-logs');
		self::deleteUploadsDirectory('auto-copy-posts-cache');
	}

	/**
	 * Remove the plugin's jobs from Action Scheduler
	 * The main plugin file (and so Action Scheduler) is not loaded during an
	 * uninstall, so the as_* functions are not available and this uses its tables
	 */
	private static function deleteScheduledActions(): void {
		global $wpdb;

		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$logs = $wpdb->prefix . 'actionscheduler_logs';

		$table_exists = $wpdb->get_var(
			$wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($actions)),
		);

		if (!$table_exists) {
			return;
		}

		$hooks = [
			'auto_copy_posts_sync',
			'auto_copy_posts_fetch_posts',
			'auto_copy_posts_create_post',
			'auto_copy_posts_sync_single_post',
			'auto_copy_posts_delete_synced_posts',
			'auto_copy_posts_delete_post',
		];
		$placeholders = implode(', ', array_fill(0, count($hooks), '%s'));

		// Logs first, they point at the actions
		$wpdb->query(
			$wpdb->prepare(
				"DELETE logs FROM {$logs} AS logs INNER JOIN {$actions} AS actions ON logs.action_id = actions.action_id WHERE actions.hook IN ({$placeholders})",
				...$hooks,
			),
		);

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$actions} WHERE hook IN ({$placeholders})",
				...$hooks,
			),
		);
	}

	/**
	 * Remove a folder the plugin created in the uploads folder, and its files
	 */
	private static function deleteUploadsDirectory(string $name): void {
		$uploads = wp_upload_dir(null, false);

		if (empty($uploads['basedir'])) {
			return;
		}

		$dir = trailingslashit($uploads['basedir']) . $name;

		if (!is_dir($dir)) {
			return;
		}

		foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
			if (is_file($file)) {
				wp_delete_file($file);
			}
		}

		@rmdir($dir);
	}

	/**
	 * Setup actions
	 */
	public function initActions(): void {
		add_action('auto_copy_posts_sync', [$this, 'sync'], 10, 0);

		add_action(
			'auto_copy_posts_fetch_posts',
			[Events::class, 'fetchPosts'],
			10,
			3,
		);
		add_action(
			'auto_copy_posts_create_post',
			[Events::class, 'createPost'],
			10,
			1,
		);
		add_action(
			'auto_copy_posts_sync_single_post',
			[Events::class, 'syncPost'],
			10,
			1,
		);

		add_action(
			'auto_copy_posts_delete_synced_posts',
			[Events::class, 'deletePosts'],
			10,
			1,
		);

		add_action(
			'auto_copy_posts_delete_post',
			[Events::class, 'deletePost'],
			10,
			1,
		);

		add_action('add_meta_boxes', [$this, 'addMetaboxToPosts'], 10, 2);
		add_action('admin_menu', [$this, 'addSettingsPage']);
		add_action('admin_init', [$this, 'checkForManualSync']);

		add_action(
			'admin_enqueue_scripts',
			[$this, 'pluginScriptsStyles'],
			10,
			0,
		);

		add_action('admin_init', [$this, 'saveUnregisteredSettings'], 10, 0);
		add_action('admin_init', [$this, 'settingPageActions'], 10, 0);
	}

	/**
	 * Setup filters
	 */
	public function initFilters(): void {
		add_filter(
			'auto_copy_posts_sync_schedule',
			[$this, 'filterSyncSchedule'],
			10,
			1,
		);

		add_filter('auto_copy_posts_site_url', [$this, 'filterSiteUrl'], 10, 1);

		add_filter(
			'auto_copy_posts_post_per_page',
			[$this, 'filterPostsPerPage'],
			10,
			1,
		);

		add_filter(
			'auto_copy_posts_author_id',
			[$this, 'filtersAuthorId'],
			10,
			1,
		);

		add_filter(
			'auto_copy_posts_log_errors',
			[$this, 'filtersLogErrors'],
			10,
			1,
		);

		add_filter(
			'auto_copy_posts_post_images',
			[$this, 'filtersPostImages'],
			10,
			1,
		);

		add_filter(
			'auto_copy_posts_post_title_matching',
			[$this, 'filtersPostTitleMatching'],
			10,
			1,
		);

		add_filter(
			'auto_copy_posts_delete_duplicate_images',
			[$this, 'filtersPostDeleteDuplicateImages'],
			10,
			1,
		);
	}

	/**
	 * Plugin settings
	 */
	public static function pluginSettingFields(): array {
		return [
			[
				'name' => 'auto_copy_posts_sync_schedule',
				'title' => 'Sync Schedule',
				'description' => 'The CRON schedule the active job runs on',
				'value' => get_option(
					'auto_copy_posts_sync_schedule',
					self::DEFAULT_SYNC_SCHEDULE,
				),
			],
			[
				'name' => 'auto_copy_posts_site_url',
				'title' => 'Site URL',
				'description' => 'The WordPress Site URL to copy posts from',
				'value' => get_option(
					'auto_copy_posts_site_url',
					self::DEFAULT_SITE_URL,
				),
			],
			[
				'name' => 'auto_copy_posts_post_per_page',
				'title' => 'Posts Per Page',
				'description' => 'How many posts are grabbed at once',
				'value' => get_option(
					'auto_copy_posts_post_per_page',
					self::DEFAULT_POSTS_PER_PAGE,
				),
			],
			[
				'name' => 'auto_copy_posts_author_id',
				'title' => 'Author ID',
				'description' => 'The author to associate the synced posts to',
				'value' => get_option(
					'auto_copy_posts_author_id',
					self::DEFAULT_POSTS_AUTHOR_ID,
				),
			],
			[
				'name' => 'auto_copy_posts_log_errors',
				'title' => 'Log plugin errors',
				'description' => 'Log plugin errors to a local file',
				'value' => get_option(
					'auto_copy_posts_log_errors',
					self::DEFAULT_LOG_ERRORS,
				),
			],
			[
				'name' => 'auto_copy_posts_post_images',
				'title' => 'Copy Post images',
				'description' =>
					'If relative images are found in the post if they should be downloaded and made relative',
				'value' => get_option(
					'auto_copy_posts_post_images',
					self::DEFAULT_COPY_POST_IMAGES,
				),
			],
			[
				'name' => 'auto_copy_posts_delete_duplicate_images',
				'title' => 'Delete duplicate images',
				'description' =>
					'If more than one copy of an copied image already exists locally, delete the duplicates ',
				'value' => get_option(
					'auto_copy_posts_delete_duplicate_images',
					self::DEFAULT_DELETE_DUPLICATE_IMAGES,
				),
			],
			[
				'name' => 'auto_copy_posts_post_title_matching',
				'title' => 'Skip matching posts',
				'description' =>
					'If a post has the same title as a post being synced over, skip it',
				'value' => get_option(
					'auto_copy_posts_post_title_matching',
					self::DEFAULT_POST_TITLE_MATCHING,
				),
			],
		];
	}

	/**
	 * Plugin post type settings
	 */
	public static function plugin_setting_post_type_fields(): array {
		// Fetch post settings json
		global $wpdb;
		$saved_data = $wpdb->get_results(
			"SELECT * FROM {$wpdb->prefix}options WHERE option_name LIKE 'auto_copy_posts_custom_post_%' ORDER BY option_id",
		);

		$fields = [];

		$default_fields = [
			[
				'name' => 'auto_copy_posts_custom_post_type_single_name_1',
				'type' => 'text',
				'title' => 'Post Type Single Name - 1',
				'description' => 'Single name of the post type being synced',
				'value' => self::DEFAULT_POST_TYPE_SINGLE,
			],
			[
				'name' => 'auto_copy_posts_custom_post_type_plural_name_1',
				'type' => 'text',
				'title' => 'Post Type Plural Name - 1',
				'description' => 'Plural name of the post type being synced',
				'value' => self::DEFAULT_POST_TYPE_PLURAL,
			],
			[
				'name' =>
					'auto_copy_posts_custom_post_type_local_single_name_1',
				'type' => 'text',
				'title' => 'Post Type Single Destination Name - 1',
				'description' =>
					'Single name of the local post type being synced',
				'value' => self::DEFAULT_POST_TYPE_SINGLE,
			],
			[
				'name' =>
					'auto_copy_posts_custom_post_type_local_plural_name_1',
				'type' => 'text',
				'title' => 'Post Type Plural Destination Name - 1',
				'description' =>
					'Plural name of the local post type being synced',
				'value' => self::DEFAULT_POST_TYPE_PLURAL,
			],
			[
				'name' => 'auto_copy_posts_custom_post_type_category_1',
				'type' => 'text',
				'title' => 'Post Type Local Category - 1',
				'description' => 'Local category post gets placed in',
				'value' => '',
			],
			[
				'name' => 'auto_copy_posts_custom_post_type_content_field_1',
				'type' => 'text',
				'title' => 'Post Type Content Field - 1',
				'description' =>
					'Optional, if the post content lives in a custom field',
				'value' => '',
			],
			[
				'name' =>
					'auto_copy_posts_custom_post_type_featured_image_field_1',
				'type' => 'text',
				'title' => 'Post Type Featured Image Field - 1',
				'description' =>
					'Optional, if the post featured image lives in a custom field',
				'value' => '',
			],
		];

		if (!empty($saved_data)) {
			// The number of groups is the highest group number saved, which keeps
			// working if the number of fields per group changes between versions
			$groups = 1;
			foreach ($saved_data as $saved_field) {
				$groups = max($groups, self::groupNumber($saved_field->option_name));
			}

			for ($i = 0; $i < $groups; $i++) {
				$key = $i + 1;

				foreach ($default_fields as $field) {
					$name = substr($field['name'], 0, -1) . $key;
					$title = str_replace('- 1', '- ' . $key, $field['title']);
					$value = get_option($name); // the SQL query results gets cached, get_option does not

					$field['name'] = $name;
					$field['title'] = $title;
					$field['value'] = $value;

					$fields[] = $field;
				}
			}
		} else {
			$fields = $default_fields;
		}

		return $fields;
	}

	/**
	 * Setup the plugin settings
	 */
	public function initSettings(): void {
		// Register the settings section
		add_settings_section(
			'auto_copy_posts_wordpress_settings',
			'Auto Copy Posts for WordPress Settings',
			[$this, 'create_settings_section'],
			'auto-copy-posts-wordpress',
		);

		$fields = self::pluginSettingFields();

		foreach ($fields as $field) {
			register_setting('auto_copy_posts_wordpress', $field['name'], [
				'sanitize_callback' => $this->settingSanitizer($field['name']),
			]);

			add_settings_field(
				$field['name'],
				$field['title'],
				[$this, 'render_settings_field'],
				'auto-copy-posts-wordpress',
				'auto_copy_posts_wordpress_settings',
				$field,
			);
		}

		$fields = self::plugin_setting_post_type_fields();

		foreach ($fields as $field) {
			register_setting('auto_copy_posts_wordpress', $field['name'], [
				'type' => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			]);

			add_settings_field(
				$field['name'],
				$field['title'],
				[$this, 'render_settings_field'],
				'auto-copy-posts-wordpress',
				'auto_copy_posts_wordpress_settings',
				$field,
			);
		}
	}

	/**
	 * Validate a setting on save, an invalid value keeps the previous one
	 */
	public function settingSanitizer(string $name): callable {
		return function ($value) use ($name) {
			$value = is_string($value) ? trim(sanitize_text_field($value)) : '';
			$previous = get_option($name);

			$reject = function (string $message) use ($name, $previous) {
				add_settings_error($name, $name . '_invalid', $message);

				return $previous;
			};

			switch ($name) {
				case 'auto_copy_posts_site_url':
					if ($value === '') {
						return '';
					}

					$url = esc_url_raw($value, ['http', 'https']);

					if (empty($url) || empty(parse_url($url, PHP_URL_HOST))) {
						return $reject(
							'Site URL must be a full URL starting with https://',
						);
					}

					return untrailingslashit($url);

				case 'auto_copy_posts_post_per_page':
					if (!ctype_digit($value) || (int) $value < 1) {
						return $reject('Posts per page must be a number from 1 to 100');
					}

					// The WordPress REST API rejects anything over 100
					return (string) min((int) $value, 100);

				case 'auto_copy_posts_author_id':
					if (!ctype_digit($value) || !get_userdata((int) $value)) {
						return $reject('Author ID must be the ID of an existing user');
					}

					return (string) (int) $value;

				case 'auto_copy_posts_sync_schedule':
					if (!self::isValidCron($value)) {
						return $reject(
							'Sync schedule must be a valid cron expression, like 0 4,14 * * *',
						);
					}

					return $value;

				case 'auto_copy_posts_log_errors':
				case 'auto_copy_posts_post_images':
				case 'auto_copy_posts_delete_duplicate_images':
				case 'auto_copy_posts_post_title_matching':
					$truthy = ['true', '1', 'yes', 'on'];

					return in_array(strtolower($value), $truthy, true)
						? 'true'
						: 'false';
			}

			return $value;
		};
	}

	/**
	 * Check a cron expression with the parser Action Scheduler uses
	 */
	public static function isValidCron(string $schedule): bool {
		if (!preg_match('/^(\\S+\\s+){4}\\S+$/', $schedule)) {
			return false;
		}

		if (!class_exists('CronExpression')) {
			return true;
		}

		try {
			\CronExpression::factory($schedule);
		} catch (\Throwable $e) {
			return false;
		}

		return true;
	}

	/**
	 * Save settings that have not been registered yet
	 */
	public function saveUnregisteredSettings(): void {
		if (!self::isSettingsRequest()) {
			return;
		}

		// Same capability options.php requires, checked before anything is saved
		if (!current_user_can('manage_options')) {
			return;
		}

		$nonce = isset($_POST['_wpnonce'])
			? sanitize_text_field(wp_unslash($_POST['_wpnonce']))
			: '';

		if (!wp_verify_nonce($nonce, 'auto_copy_posts_wordpress-options')) {
			return;
		}

		// Remove fields that are already registered
		$data = wp_unslash($_POST);
		$default_fields = self::pluginSettingFields();
		$default_post_type_fields = self::plugin_setting_post_type_fields();

		foreach ($default_fields as $field) {
			unset($data[$field['name']]);
		}

		foreach ($default_post_type_fields as $field) {
			unset($data[$field['name']]);
		}

		// One last check to prevent data from sneaking in
		$fields_to_update = [];
		foreach ($data as $key => $value) {
			// Option names must start with the prefix and end in a group number
			$test = preg_match(
				'/^auto_copy_posts_custom_post_type_[a-z_]+_[0-9]+$/',
				(string) $key,
			);

			if ($test && is_string($value)) {
				$fields_to_update[$key] = sanitize_text_field($value);
			}
		}

		// Update fields
		foreach ($fields_to_update as $key => $value) {
			update_option($key, $value);
		}

		return;
	}

	/**
	 * Setup custom taxonomy saved in option
	 */
	public function initTaxonomy(): void {
		$registered_taxonomies = get_option(
			'auto_copy_posts_registered_taxonomies',
			[],
		);

		if (empty($registered_taxonomies)) {
			return;
		}

		foreach ($registered_taxonomies as $taxonomy) {
			register_taxonomy(
				$taxonomy['name'],
				[$taxonomy['post_type_single']],
				self::taxonomyArgs($taxonomy['name']),
			);
		}
	}

	/**
	 * Arguments for a taxonomy created by the plugin
	 */
	public static function taxonomyArgs(string $name): array {
		$pretty_name = ucwords(str_replace(['-', '_'], ' ', $name));

		return [
			'hierarchical' => true,
			'show_ui' => true,
			'show_admin_column' => true,
			'has_archive' => true,
			'labels' => [
				'name' => $pretty_name,
				'singular_name' => $pretty_name,
			],
		];
	}

	/**
	 * Setup custom post types saved as local post types to sync to
	 */
	public function initPostTypes(): void {
		// Fetch possible post types
		$post_types = self::possibleLocalPostTypes();

		if (empty($post_types)) {
			return;
		}

		// Loop thru and check if existing, create if not
		foreach ($post_types as $type) {
			if (post_type_exists($type)) {
				continue;
			}

			// Minimal options here
			$args = [
				'labels' => [
					'name' => $type,
					'singular_name' => $type,
				],
				'public' => true,
				'has_archive' => true,
			];

			register_post_type($type, $args);
		}
	}

	/**
	 * Setup Blade for templating
	 */
	public static function initBladeViews() {
		$views = __DIR__ . '/resources/pages';

		return new Blade($views, self::bladeCacheDir());
	}

	/**
	 * Where Blade writes compiled templates. The plugin folder is not always
	 * writable (read only deploys), so fall back to the uploads folder
	 */
	public static function bladeCacheDir(): string {
		$plugin_cache = __DIR__ . '/cache';

		if (
			(is_dir($plugin_cache) || wp_mkdir_p($plugin_cache)) &&
			wp_is_writable($plugin_cache)
		) {
			return $plugin_cache;
		}

		$uploads = wp_upload_dir(null, false);

		if (empty($uploads['error']) && !empty($uploads['basedir'])) {
			$dir = trailingslashit($uploads['basedir']) . 'auto-copy-posts-cache';

			if (self::protectedDirectory($dir)) {
				return $dir;
			}
		}

		return get_temp_dir();
	}

	/**
	 * Create a folder that cannot be browsed or requested directly
	 */
	public static function protectedDirectory(string $dir): bool {
		if (is_dir($dir)) {
			return true;
		}

		if (!wp_mkdir_p($dir)) {
			return false;
		}

		// Apache 2.4 and 2.2 deny rules, plus an index file for other servers
		file_put_contents(
			$dir . '/.htaccess',
			"<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
		);
		file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");

		return true;
	}

	/**
	 * Enqueue plugin scripts and styles
	 */
	public static function pluginScriptsStyles(): void {
		// The screen is not always set, for example in some ajax requests
		$screen = function_exists('get_current_screen')
			? get_current_screen()
			: null;

		if (!$screen || $screen->base != 'settings_page_auto-copy-posts-wordpress') {
			return;
		}

		wp_enqueue_script(
			'auto-copy-posts-for-wordpress-script',
			plugin_dir_url(__FILE__) . '/resources/build/build.js',
			[],
			AUTO_COPY_POSTS_VERSION,
		);

		wp_enqueue_style(
			'auto-copy-posts-for-wordpress-style',
			plugin_dir_url(__FILE__) . '/resources/build/build.css',
			[],
			AUTO_COPY_POSTS_VERSION,
			false,
		);
	}

	/**
	 * The sync action that basically runs the plugin
	 */
	public function sync(): void {
		$events = new Events();
		$events->schedulePosts();
	}

	/**
	 * Call the metabox creation
	 */
	public function addMetaboxToPosts(
		string $post_type = '',
		$post = null
	): void {
		// add_meta_boxes runs once per edit screen, with the post being edited
		if (!$post instanceof \WP_Post) {
			return;
		}

		$url = get_post_meta(
			$post->ID,
			'auto_copy_posts_original_url',
			true,
		);

		if (empty($url)) {
			return;
		}

		if (!in_array($post_type, self::possibleLocalPostTypes(), true)) {
			return;
		}

		add_meta_box(
			'auto_copy_posts_post_information',
			'Auto Copy Post Information',
			[$this, 'create_post_metabox'],
			$post_type,
			'side',
			'high',
		);
	}

	/**
	 * Add the plugin settings page
	 */
	public function addSettingsPage(): void {
		// TODO - add filter for who can view the plugin settings
		add_options_page(
			'Auto Copy Posts for WordPress',
			'Auto Copy Settings',
			'activate_plugins',
			'auto-copy-posts-wordpress',
			[$this, 'create_settings_page'],
		);
	}

	/**
	 * Create the actual plugin settings page
	 */
	public function create_settings_page(): void {
		global $wpdb;

		$blade = $GLOBALS['blade-autocopy'];
		$notice = null;

		// The table can be long, so show it a page at a time
		$per_page = 50;
		$paged = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}postmeta WHERE meta_key = %s",
				'auto_copy_posts_original_id',
			),
		);

		$posts = $wpdb->get_results(
			$wpdb->prepare(
				"
SELECT meta.`post_id`, meta.`meta_value`, posts.`post_title`, posts.`post_date`
FROM {$wpdb->prefix}postmeta as `meta`
LEFT JOIN {$wpdb->prefix}posts as `posts` ON meta.`post_id` = posts.`id`
WHERE meta.`meta_key` = %s
ORDER BY posts.`post_date` DESC
LIMIT %d OFFSET %d
",
				'auto_copy_posts_original_id',
				$per_page,
				($paged - 1) * $per_page,
			),
		);

		$pagination = paginate_links([
			'base' => add_query_arg(
				'paged',
				'%#%',
				admin_url('options-general.php?page=auto-copy-posts-wordpress'),
			),
			'format' => '',
			'current' => $paged,
			'total' => max(1, (int) ceil($total / $per_page)),
		]);

		$errors = '';

		$error_log = self::logFilePath();

		if ($error_log && file_exists($error_log)) {
			// Log lines contain remote data (titles, exception text), so escape
			// before adding the <br /> tags the template prints unescaped
			$errors = nl2br(esc_html((string) file_get_contents($error_log)));
		}

		if (isset($_GET['notice'])) {
			$notice = match ($_GET['notice']) {
				'dispatch' => 'Sync scheduled',
				'delete' => 'Sync posts scheduled to be deleted',
				'site_url_error' => 'Site URL needs to be set',
				default => null,
			};
		}

		echo $blade->render('admin.settings', [
			'posts' => $posts,
			'total_posts' => $total,
			'pagination' => $pagination,
			'errors' => $errors,
			'plugin_version' => AUTO_COPY_POSTS_VERSION,
			'notice' => $notice,
		]);
	}

	/**
	 * Create the settings section
	 */
	public function create_settings_section($args): void {
		echo '<p>These will override the default settings but will not override any applied filters.</p>';
	}

	/**
	 * Render settings output
	 */
	public function render_settings_field($args): void {
		$blade = $GLOBALS['blade-autocopy'];

		echo $blade->render('admin.partials.text-input', [
			'args' => $args,
		]);
	}

	/**
	 * Setting page actions
	 */
	public function settingPageActions(): void {
		if (!is_admin()) {
			return;
		}

		$page = !empty($_GET['page'])
			? sanitize_text_field(wp_unslash($_GET['page']))
			: null;
		$is_auto_copy_plugin = $page === 'auto-copy-posts-wordpress';

		if (!$is_auto_copy_plugin) {
			return;
		}

		// Actions are POST only and need the same capability as the settings page
		$action = !empty($_POST['auto_copy_posts_action'])
			? sanitize_key(wp_unslash($_POST['auto_copy_posts_action']))
			: null;

		if (empty($action) || !in_array($action, ['dispatch', 'delete'], true)) {
			return;
		}

		if (!current_user_can('activate_plugins')) {
			wp_die(
				esc_html__('You do not have permission to do this.'),
				'',
				['response' => 403],
			);
		}

		check_admin_referer('auto_copy_posts_' . $action);

		if ($action === 'dispatch') {
			$base_url = self::getSiteUrl();

			if (empty($base_url)) {
				$url = admin_url(
					'options-general.php?page=auto-copy-posts-wordpress&notice=site_url_error',
				);

				wp_redirect($url);
				die();
			}

			// Someone clicked the button, so copy everything even if unchanged
			Events::schedulePosts(true);

			$url = admin_url(
				'options-general.php?page=auto-copy-posts-wordpress&notice=dispatch',
			);

			wp_redirect($url);
			die();
		} elseif ($action === 'delete') {
			do_action('auto_copy_posts_delete_synced_posts');

			$url = admin_url(
				'options-general.php?page=auto-copy-posts-wordpress&notice=delete',
			);

			wp_redirect($url);
			die();
		}
	}

	/**
	 * Create the metabox content
	 */
	public function create_post_metabox(\WP_Post $post) {
		$post_id = $post->ID;

		$user_timezone = wp_timezone_string();

		$modification_date = get_post_meta(
			$post_id,
			'auto_copy_posts_original_modification_date',
			true,
		);
		$modification_date_formatted = Carbon::parse($modification_date)
			->setTimezone($user_timezone)
			->format('M d, Y');

		$last_synced_date = get_post_meta(
			$post_id,
			'auto_copy_posts_last_synced_date_gtm',
			true,
		);

		$last_synced_date_formatted = Carbon::parse($last_synced_date)
			->setTimezone($user_timezone)
			->format('M d, Y g:i a');

		$url = get_post_meta($post_id, 'auto_copy_posts_original_url', true);

		$is_syncing = !empty($_GET['auto_copy_posts_syncing'])
			? $_GET['auto_copy_posts_syncing']
			: false;

		$blade = $GLOBALS['blade-autocopy'];

		// admin_url works on subdirectory installs and with a moved wp-admin
		$current_url = admin_url('post.php?post=' . $post_id . '&action=edit');
		$sync_url = add_query_arg(
			[
				'auto_copy_posts_syncing' => 'true',
				'_wpnonce' => wp_create_nonce(self::syncNonceAction($post_id)),
			],
			$current_url,
		);

		echo $blade->render('admin.partials.metabox', [
			'url' => $url,
			'modification_date_formatted' => $modification_date_formatted,
			'last_synced_date_formatted' => $last_synced_date_formatted,
			'is_syncing' => $is_syncing,
			'current_url' => $current_url,
			'sync_url' => $sync_url,
		]);
	}

	/**
	 * Nonce action for syncing a single post
	 */
	public static function syncNonceAction(int $post_id): string {
		return 'auto_copy_posts_sync_' . $post_id;
	}

	/**
	 * Run a manual sync
	 */
	public function checkForManualSync(): void {
		// Admin only, never on the front end
		if (!is_admin() || empty($_GET['auto_copy_posts_syncing'])) {
			return;
		}

		$post_id = isset($_GET['post']) ? absint($_GET['post']) : 0;

		if (!$post_id || !current_user_can('edit_post', $post_id)) {
			return;
		}

		$nonce = isset($_GET['_wpnonce'])
			? sanitize_text_field(wp_unslash($_GET['_wpnonce']))
			: '';

		if (!wp_verify_nonce($nonce, self::syncNonceAction($post_id))) {
			return;
		}

		// Only posts that were copied by this plugin can be synced
		if (!get_post_meta($post_id, 'auto_copy_posts_original_id', true)) {
			return;
		}

		// Check to make sure its not already scheduled
		$scheduled_job = as_get_scheduled_actions(
			[
				'hook' => 'auto_copy_posts_sync_single_post',
				'status' => 'pending',
				'args' => [
					'post_id' => $post_id,
				],
			],
			'ARRAY_A',
		);

		if (!empty($scheduled_job)) {
			return;
		}

		as_schedule_single_action(
			time(),
			'auto_copy_posts_sync_single_post',
			[
				'post_id' => $post_id,
			],
			'auto_copy_posts_sync_post',
		);
	}

	/**
	 * Filter for how often the sync should run
	 */
	public function filterSyncSchedule(string $schedule): string {
		return $schedule;
	}

	/**
	 * Filter for the base site url
	 */
	public function filterSiteUrl(string $url): string {
		return $url;
	}

	/**
	 * Posts per page when hitting the REST API
	 */
	public function filterPostsPerPage(int|string $posts): int {
		return (int) $posts;
	}

	/**
	 * Posts per page when hitting the REST API
	 */
	public function filtersAuthorId(int|string $id): int {
		return (int) $id;
	}

	/**
	 * The post type used for adding the metabox
	 */
	public function filtersPostTypeSingle(string $post_type): string {
		return $post_type;
	}

	/**
	 * The post type used when hitting the REST API
	 */
	public function filtersPostTypePlural(string $post_type): string {
		return $post_type;
	}

	/**
	 * The post type used when hitting the REST API
	 */
	public function filtersLogErrors(bool $answer): bool {
		return $answer;
	}

	/**
	 * The post type used when hitting the REST API
	 */
	public function filtersPostImages(bool $filter): bool {
		return $filter;
	}

	/**
	 * If existing posts share the same title as a new post, skip it
	 */
	public function filtersPostTitleMatching(bool $match): bool {
		return $match;
	}

	/**
	 * If more than one copy of an copied image already exists locally, delete the duplicates
	 */
	public function filtersPostDeleteDuplicateImages(bool $filter): bool {
		return $filter;
	}

	/**
	 * Return a post transient name with the option to create it
	 */
	public static function postTransient(
		array $post,
		bool $create = false
	): string {
		$post_id = self::mutatePostId($post['id']);

		if (empty($post_id)) {
			AutoCopy::logError('No site url set when fetching transient');
			return '';
		}

		$name = 'auto_copy_posts_temp_' . $post_id;

		if ($create) {
			$post = json_encode($post);

			set_transient($name, $post, DAY_IN_SECONDS);
		}

		return $name;
	}

	/**
	 * Get the site url for the API
	 */
	public static function getSiteUrl(): string {
		$base_url = apply_filters(
			'auto_copy_posts_site_url',
			self::pluginSetting('auto_copy_posts_site_url'),
		);

		if (empty($base_url)) {
			return '';
		}

		$base_url = rtrim($base_url, '/');

		return $base_url . '/wp-json/wp/v2/';
	}

	/**
	 * The scheme and host of a url, no path or trailing slash
	 */
	public static function siteOrigin(string $url): string {
		$parts = parse_url($url);

		if (empty($parts['host'])) {
			return '';
		}

		$scheme = !empty($parts['scheme']) ? $parts['scheme'] : 'https';
		$port = !empty($parts['port']) ? ':' . $parts['port'] : '';

		return $scheme . '://' . $parts['host'] . $port;
	}

	/**
	 * The host of the site being copied from, lowercase and without www.
	 * Empty if the site url is not set or has no host
	 */
	public static function siteHost(): string {
		$host = parse_url(self::getSiteUrl(), PHP_URL_HOST);

		return empty($host) ? '' : Events::normalizeHost($host);
	}

	/**
	 * Append the full site host to the post id, so sites that only differ in
	 * a subdomain or in the domain ending can not share an id
	 * Empty if there is no site host
	 */
	public static function mutatePostId(int $id): string {
		$host = self::siteHost();

		return $host === '' ? '' : $host . '_' . $id;
	}

	/**
	 * The id format used before the full host was included, it only kept the second to last host label
	 * (example.co.uk became co). Only used to find posts copied by older versions
	 */
	public static function legacyPostId(int $id): string {
		$host = self::siteHost();

		if ($host === '') {
			return '';
		}

		$host_url_parts = explode('.', $host);

		array_pop($host_url_parts);

		return (string) end($host_url_parts) . '_' . $id;
	}

	/**
	 * Transform mutated post id back to just an id
	 */
	public static function stripPostId(string $id): string {
		$id_parts = explode('_', $id);

		return end($id_parts);
	}

	/**
	 * Write to local log
	 */
	public static function logError(string $error_message): void {
		$log_errors = apply_filters(
			'auto_copy_posts_log_errors',
			self::pluginSetting('auto_copy_posts_log_errors'),
		);

		if (!$log_errors) {
			return;
		}

		$log_file = self::logFilePath();

		if (!$log_file) {
			return;
		}

		// Start over rather than growing forever
		if (
			file_exists($log_file) &&
			filesize($log_file) > self::LOG_MAX_BYTES
		) {
			wp_delete_file($log_file);
		}

		$error_message = $error_message . PHP_EOL;

		error_log($error_message, 3, $log_file);
	}

	/**
	 * Path to the error log, kept in uploads so it survives plugin updates
	 * The directory is protected and the file name is not guessable
	 * Returns an empty string if the directory cannot be created
	 */
	public static function logFilePath(): string {
		$uploads = wp_upload_dir(null, false);

		if (!empty($uploads['error']) || empty($uploads['basedir'])) {
			return '';
		}

		$dir = trailingslashit($uploads['basedir']) . 'auto-copy-posts-logs';

		if (!self::protectedDirectory($dir)) {
			return '';
		}

		$name = 'error-' . substr(wp_hash('auto_copy_posts_log'), 0, 16) . '.log';

		return $dir . '/' . $name;
	}

	/**
	 * Grab setting value
	 * Not a fan of this, but wanted to keep defaults if you didn't touch the settings
	 */
	public static function pluginSetting($setting): string|bool {
		if ($setting == 'auto_copy_posts_sync_schedule') {
			return get_option(
				'auto_copy_posts_sync_schedule',
				self::DEFAULT_SYNC_SCHEDULE,
			);
		}

		if ($setting == 'auto_copy_posts_site_url') {
			return get_option(
				'auto_copy_posts_site_url',
				self::DEFAULT_SITE_URL,
			);
		}

		if ($setting == 'auto_copy_posts_post_per_page') {
			return get_option(
				'auto_copy_posts_post_per_page',
				self::DEFAULT_POSTS_PER_PAGE,
			);
		}

		if ($setting == 'auto_copy_posts_author_id') {
			return get_option(
				'auto_copy_posts_author_id',
				self::DEFAULT_POSTS_AUTHOR_ID,
			);
		}

		if ($setting == 'auto_copy_posts_log_errors') {
			$value = get_option(
				'auto_copy_posts_log_errors',
				self::DEFAULT_LOG_ERRORS,
			);

			if ($value == 'false' || !$value) {
				return false;
			}

			return true;
		}

		if ($setting == 'auto_copy_posts_post_images') {
			$value = get_option(
				'auto_copy_posts_post_images',
				self::DEFAULT_COPY_POST_IMAGES,
			);

			if ($value == 'false' || !$value) {
				return false;
			}

			return true;
		}

		if ($setting == 'auto_copy_posts_post_title_matching') {
			$value = get_option(
				'auto_copy_posts_post_title_matching',
				self::DEFAULT_POST_TITLE_MATCHING,
			);

			if ($value == 'false' || !$value) {
				return false;
			}

			return true;
		}

		if ($setting == 'auto_copy_posts_delete_duplicate_images') {
			$value = get_option(
				'auto_copy_posts_delete_duplicate_images',
				self::DEFAULT_DELETE_DUPLICATE_IMAGES,
			);

			if ($value == 'false' || !$value) {
				return false;
			}

			return true;
		}

		return '';
	}

	/**
	 * Returns possible post types
	 */
	public static function possibleLocalPostTypes(): array {
		global $wpdb;
		$saved_data = $wpdb->get_results(
			"SELECT * FROM {$wpdb->prefix}options WHERE option_name LIKE 'auto_copy_posts_custom_post_type_local_single_name_%' ORDER BY option_id",
		);

		$post_types = [];

		if (!empty($saved_data)) {
			foreach ($saved_data as $field) {
				$post_types[] = $field->option_value;
			}
		}

		return $post_types;
	}

	/**
	 * Returns possible external plural post types
	 */
	public static function possibleExternalPostTypes(): array {
		global $wpdb;
		$saved_data = $wpdb->get_results(
			"SELECT * FROM {$wpdb->prefix}options WHERE option_name LIKE 'auto_copy_posts_custom_post_type_plural_name_%' ORDER BY option_id",
		);

		$post_types = [];

		if (!empty($saved_data)) {
			foreach ($saved_data as $field) {
				$post_types[] = $field->option_value;
			}
		}

		return $post_types;
	}

	/**
	 * The post type group number at the end of an option name, 0 if there is none
	 */
	public static function groupNumber(string $option_name): int {
		return preg_match('/_(\\d+)$/', $option_name, $matches)
			? (int) $matches[1]
			: 0;
	}

	/**
	 * Find the name of the first option that starts with a prefix and holds a value
	 * Everything goes through prepare(), values can come from the remote site
	 */
	private static function findOptionNameByValue(
		string $prefix,
		string $value
	): string|bool {
		global $wpdb;

		$name = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->prefix}options WHERE option_name LIKE %s AND option_value = %s ORDER BY option_id LIMIT 1",
				$wpdb->esc_like($prefix) . '%',
				$value,
			),
		);

		return !empty($name) ? $name : false;
	}

	/**
	 * Read the option that shares a numeric suffix with the matched option
	 */
	private static function relatedOptionValue(
		string $matched_name,
		string $related_prefix
	): string|bool {
		$id = self::groupNumber($matched_name);

		$value = get_option($related_prefix . $id, false);

		return $value === false ? false : (string) $value;
	}

	/**
	 * Returns the a local single post type from a external plural post type
	 */
	public static function pluralToLocalSinglePostType(string $plural): string {
		$name = self::findOptionNameByValue(
			'auto_copy_posts_custom_post_type_plural_name_',
			$plural,
		);

		if (!$name) {
			return self::DEFAULT_POST_TYPE_SINGLE;
		}

		$local = self::relatedOptionValue(
			$name,
			'auto_copy_posts_custom_post_type_local_single_name_',
		);

		return $local === false ? self::DEFAULT_POST_TYPE_SINGLE : $local;
	}

	/**
	 * Returns the a local plural post type from a external plural post type
	 */
	public static function pluralToLocalPLuralPostType(string $plural): string {
		$name = self::findOptionNameByValue(
			'auto_copy_posts_custom_post_type_plural_name_',
			$plural,
		);

		if (!$name) {
			return self::DEFAULT_POST_TYPE_SINGLE;
		}

		$local = self::relatedOptionValue(
			$name,
			'auto_copy_posts_custom_post_type_local_plural_name_',
		);

		return $local === false ? self::DEFAULT_POST_TYPE_SINGLE : $local;
	}

	/**
	 * Returns the remote plural post type for a local single post type
	 * The reverse of pluralToLocalSinglePostType
	 */
	public static function localSingleToPluralPostType(
		string $local_single
	): string {
		$name = self::findOptionNameByValue(
			'auto_copy_posts_custom_post_type_local_single_name_',
			$local_single,
		);

		if (!$name) {
			return self::DEFAULT_POST_TYPE_PLURAL;
		}

		$plural = self::relatedOptionValue(
			$name,
			'auto_copy_posts_custom_post_type_plural_name_',
		);

		return empty($plural) ? self::DEFAULT_POST_TYPE_PLURAL : $plural;
	}

	/**
	 * Returns the a content field by using the external post type
	 */
	public static function findContentFieldByPostType(
		string $external_post_type_single
	): string|bool {
		if (empty($external_post_type_single)) {
			return false;
		}

		$name = self::findOptionNameByValue(
			'auto_copy_posts_custom_post_type_single_name_',
			$external_post_type_single,
		);

		if (!$name) {
			return false;
		}

		return self::relatedOptionValue(
			$name,
			'auto_copy_posts_custom_post_type_content_field_',
		);
	}

	/**
	 * Returns the featured image by external post type
	 */
	public static function findFeaturedImageFieldByPostType(
		string $external_post_type_single
	): string|bool {
		$name = self::findOptionNameByValue(
			'auto_copy_posts_custom_post_type_single_name_',
			$external_post_type_single,
		);

		if (!$name) {
			return false;
		}

		return self::relatedOptionValue(
			$name,
			'auto_copy_posts_custom_post_type_featured_image_field_',
		);
	}

	/**
	 * Returns the category by post type
	 */
	public static function findCategoryFieldByPostType(
		string $external_post_type_single
	): string|bool {
		$name = self::findOptionNameByValue(
			'auto_copy_posts_custom_post_type_single_name_',
			$external_post_type_single,
		);

		if (!$name) {
			return false;
		}

		return self::relatedOptionValue(
			$name,
			'auto_copy_posts_custom_post_type_category_',
		);
	}

	/**
	 * Confirms if the request is coming from the settings page
	 */
	public static function isSettingsRequest(): bool {
		if (empty($_POST)) {
			return false;
		}

		if (!is_admin()) {
			return false;
		}

		global $pagenow;

		if ($pagenow !== 'options.php') {
			return false;
		}

		if (
			!isset($_POST['option_page']) ||
			$_POST['option_page'] !== 'auto_copy_posts_wordpress'
		) {
			return false;
		}

		return true;
	}
}
