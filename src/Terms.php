<?php

namespace Nickstewart\AutoCopy;

if (!defined('ABSPATH')) {
	exit();
}

use Nickstewart\AutoCopy\AutoCopy;
use Nickstewart\AutoCopy\Events;

/**
 * Terms are tracked as ['taxonomy' => [term_id, term_id]] and are assigned with
 * wp_set_object_terms after the post is saved. That treats the ints as term IDs
 * (tags_input would read them as names) and works in cron, where there is no
 * current user for wp_insert_post to check tax_input capabilities against.
 */
class Terms {
	/**
	 * Build the term IDs for each taxonomy from the remote post's embedded terms
	 */
	public static function collect(
		array $post,
		string $local_post_type_single,
		string $local_post_type_plural
	): array {
		$term_ids = [];

		$groups = !empty($post['_embedded']['wp:term'])
			? $post['_embedded']['wp:term']
			: [];

		foreach ($groups as $terms) {
			foreach ($terms as $term) {
				if (empty($term['name']) || empty($term['taxonomy'])) {
					continue;
				}

				$taxonomy = $term['taxonomy'];

				// Anything that is not a core taxonomy may need creating
				if (!in_array($taxonomy, ['category', 'post_tag'], true)) {
					$taxonomy = Events::createOrFindTaxonomy(
						$taxonomy,
						$local_post_type_single,
						$local_post_type_plural,
					);

					if (empty($taxonomy)) {
						continue;
					}
				}

				$term_id = Events::createOrFindTerm(
					$taxonomy,
					$term['name'],
					$term['slug'] ?? null,
				);

				if ($term_id) {
					$term_ids[$taxonomy][] = $term_id;
				}
			}
		}

		return $term_ids;
	}

	/**
	 * Keep any terms added locally to a post that is being updated
	 * Not a fan of this since it should be a clean copy/update, but was a requested use case
	 */
	public static function mergeLocal(
		array $term_ids,
		int $local_post,
		string $local_post_type_single
	): array {
		foreach (get_object_taxonomies($local_post_type_single) as $taxonomy) {
			$local_ids = wp_get_object_terms($local_post, $taxonomy, [
				'fields' => 'ids',
			]);

			if (is_wp_error($local_ids) || empty($local_ids)) {
				continue;
			}

			$term_ids[$taxonomy] = array_values(
				array_unique(
					array_merge($term_ids[$taxonomy] ?? [], $local_ids),
				),
			);
		}

		return $term_ids;
	}

	/**
	 * Assign the terms, replacing whatever the post had for each taxonomy
	 */
	public static function apply(
		int $post_id,
		string $post_type,
		array $term_ids
	): void {
		foreach ($term_ids as $taxonomy => $ids) {
			$ids = array_map('intval', array_filter($ids));

			if (empty($ids) || !taxonomy_exists($taxonomy)) {
				continue;
			}

			// Core taxonomies are only for the post types that support them
			if (
				in_array($taxonomy, ['category', 'post_tag'], true) &&
				!is_object_in_taxonomy($post_type, $taxonomy)
			) {
				continue;
			}

			$result = wp_set_object_terms($post_id, $ids, $taxonomy);

			if (is_wp_error($result)) {
				AutoCopy::logError(
					'Could not set ' .
						$taxonomy .
						' terms on post ' .
						$post_id .
						', ' .
						$result->get_error_message(),
				);
			}
		}
	}
}
