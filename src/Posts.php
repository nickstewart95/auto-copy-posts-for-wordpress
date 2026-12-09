<?php

namespace Nickstewart\AutoCopy;

if (!defined('ABSPATH')) {
	exit();
}

use Nickstewart\AutoCopy\AutoCopy;

use GuzzleHttp\Client;

class Posts {
	const CONNECT_TIMEOUT_SECONDS = 10;
	const REQUEST_TIMEOUT_SECONDS = 30;

	/**
	 * HTTP client for the source site. Guzzle waits forever by default, which
	 * would hold a queue runner on a slow or unresponsive source
	 */
	public static function client(string $base_url): Client {
		$options = apply_filters('auto_copy_posts_http_options', [
			'base_uri' => $base_url,
			'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
			'timeout' => self::REQUEST_TIMEOUT_SECONDS,
		]);

		return new Client($options);
	}

	/**
	 * Helper function that returns a set of posts
	 */
	public static function requestPosts(
		int $page,
		?string $post_type = null
	): bool|array {
		$base_url = AutoCopy::getSiteUrl();

		if (empty($base_url)) {
			AutoCopy::logError('No site url set when requesting posts');
			return false;
		}

		$post_type = $post_type ?? AutoCopy::DEFAULT_POST_TYPE_PLURAL;

		$posts_per_page = apply_filters(
			'auto_copy_posts_post_per_page',
			AutoCopy::pluginSetting('auto_copy_posts_post_per_page'),
		);

		$client = self::client($base_url);

		try {
			$response = $client->request('GET', $post_type, [
				'query' => [
					'_embed' => 1,
					'per_page' => $posts_per_page,
					'page' => $page,
				],
			]);

			if ($response->getStatusCode() !== 200) {
				$error_message =
					'Error fetching posts: ' . $response->getStatusCode();
				AutoCopy::logError($error_message);

				return false;
			}
		} catch (\Exception $e) {
			AutoCopy::logError($e->getMessage());
			return false;
		}

		if (empty($response->getHeader('X-WP-TotalPages')[0])) {
			return false;
		}

		$page_count = $response->getHeader('X-WP-TotalPages')[0];
		$page_count = !empty($page_count) ? $page_count : 0;

		$posts = [];
		$posts['posts'] = json_decode($response->getBody(), true);
		$posts['post_count'] = count($posts['posts']);
		$posts['page_count'] = $page_count;

		/**
		 *  For debugging purposes, leaving this in
		 *
		 * 	AutoCopy::logError('Type: ' . $post_type . ', count: ' . $page_count . ', on page ' . $page . ' with '  .$posts['post_count'] . ' posts');
		 *
		 */

		return $posts;
	}

	/**
	 * Helper function that returns a single post
	 */
	public static function requestPost(
		int $post_id,
		?string $post_type = null
	): ?array {
		$original_post_id = get_post_meta(
			$post_id,
			'auto_copy_posts_original_id',
			true,
		);

		if (empty($original_post_id)) {
			AutoCopy::logError('No original post id found for post ' . $post_id);
			return null;
		}

		$original_post_id_stripped = AutoCopy::stripPostId($original_post_id);

		$base_url = AutoCopy::getSiteUrl();

		if (empty($base_url)) {
			AutoCopy::logError('No site url set when requesting post');
			return null;
		}

		// The remote plural post type, worked out from the local post's type
		if (empty($post_type)) {
			$post_type = AutoCopy::localSingleToPluralPostType(
				(string) get_post_type($post_id),
			);
		}

		$post_type = apply_filters(
			'auto_copy_posts_post_type_plural',
			$post_type,
		);

		$client = self::client($base_url);

		try {
			$response = $client->request('GET', $post_type, [
				'query' => [
					'_embed' => 1,
					'include' => $original_post_id_stripped,
				],
			]);

			if ($response->getStatusCode() !== 200) {
				$error_message =
					'Error fetching single post: ' . $response->getStatusCode();
				AutoCopy::logError($error_message);

				return null;
			}
		} catch (\Exception $e) {
			AutoCopy::logError($e->getMessage());
			return null;
		}

		$posts = json_decode($response->getBody(), true);

		return is_array($posts) ? $posts : null;
	}

	/**
	 * Fetch a featured image by attachment ID
	 */
	public static function requestMediaAttachment($id, $post_id): string|bool {
		$base_url = AutoCopy::getSiteUrl();

		if (empty($base_url)) {
			AutoCopy::logError(
				'No site url set when requesting media attachment',
			);
			return false;
		}

		$client = self::client($base_url);

		try {
			$response = $client->request('GET', 'media/' . $id, [
				'query' => [
					'_embed' => 1,
				],
			]);

			if ($response->getStatusCode() !== 200) {
				$error_message =
					'Error fetching media attachment: ' .
					$response->getStatusCode();
				AutoCopy::logError($error_message);

				return false;
			}
		} catch (\Exception $e) {
			AutoCopy::logError(
				'Error fetching attachment for post ' . $post_id,
			);
			AutoCopy::logError($e->getMessage());
			return false;
		}

		$attachment = json_decode($response->getBody(), true);

		// source_url is the file's URL, guid is only an identifier and can point
		// at an old domain or http
		$url = $attachment['source_url'] ?? ($attachment['guid']['rendered'] ?? '');

		if (empty($url) || !is_string($url)) {
			AutoCopy::logError('No source url found for attachment ' . $id);
			return false;
		}

		return $url;
	}
}
