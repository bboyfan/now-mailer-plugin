<?php
/**
 * Campaign catalog queries for the current WordPress user.
 *
 * @package NowCRM
 */

namespace NowCRM\Campaign;

use NowCRM\Support\Capabilities;

defined( 'ABSPATH' ) || exit;

final class Catalog {

	public static function can_list(): bool {
		$type = get_post_type_object( Campaigns::POST_TYPE );

		return Capabilities::can_manage_contacts() && $type && current_user_can( $type->cap->edit_posts );
	}

	/**
	 * Query arguments shared by the list and the status counts.
	 *
	 * The arguments restrict the result to campaigns the current user can
	 * actually edit, so counts and rows agree.
	 *
	 * @param string $status Campaign state, or "all".
	 * @param string $search Search term.
	 * @return array<string, mixed>
	 */
	public static function query_args( string $status, string $search ): array {
		$post_type = get_post_type_object( Campaigns::POST_TYPE );
		$args      = array(
			'post_type'           => Campaigns::POST_TYPE,
			'post_status'         => array( 'draft', 'publish', 'pending', 'future' ),
			'ignore_sticky_posts' => true,
		);

		if ( $post_type && ! current_user_can( $post_type->cap->edit_others_posts ) ) {
			$args['author'] = get_current_user_id();
		}

		if ( $post_type && ! current_user_can( $post_type->cap->edit_published_posts ) ) {
			$args['post_status'] = array( 'draft', 'pending' );
		}

		if ( $post_type && current_user_can( $post_type->cap->edit_private_posts ) ) {
			$args['post_status'][] = 'private';
		}

		if ( '' !== $search ) {
			$args['s'] = $search;
		}

		$exclude = Recurring::exclude_meta_query();

		if ( Campaigns::STATUS_DRAFT === $status ) {
			$args['meta_query'] = array(
				'relation' => 'AND',
				$exclude,
				array(
					'relation' => 'OR',
					array(
						'key'   => Campaigns::META_STATUS,
						'value' => Campaigns::STATUS_DRAFT,
					),
					array(
						'key'     => Campaigns::META_STATUS,
						'compare' => 'NOT EXISTS',
					),
				),
			);
		} elseif ( 'all' !== $status ) {
			$args['meta_query'] = array(
				'relation' => 'AND',
				$exclude,
				array(
					'key'   => Campaigns::META_STATUS,
					'value' => $status,
				),
			);
		} else {
			$args['meta_query'] = $exclude;
		}

		return $args;
	}
}
