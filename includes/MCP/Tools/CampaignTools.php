<?php
/**
 * Campaign MCP tools.
 *
 * @package NowCRM
 */

namespace NowCRM\MCP\Tools;

use NowCRM\Campaign\Campaigns;
use NowCRM\Campaign\Catalog;
use NowCRM\Campaign\Delivery;
use NowCRM\MCP\Helpers\McpHelper;
use NowCRM\Support\Settings;

defined( 'ABSPATH' ) || exit;

final class CampaignTools {

	/**
	 * List campaigns.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function listCampaigns( array $params ) {
		$page     = McpHelper::integer( $params, 'page', 1, 1 );
		$per_page = McpHelper::per_page( $params, 20 );
		$search   = McpHelper::string( $params, 'search', '' );
		$status   = McpHelper::string( $params, 'status', 'all' );

		foreach ( array( $page, $per_page, $search, $status ) as $value ) {
			if ( is_wp_error( $value ) ) {
				return $value;
			}
		}

		$statuses = array( 'all', Campaigns::STATUS_DRAFT, Campaigns::STATUS_SCHEDULED, Campaigns::STATUS_SENDING, Campaigns::STATUS_PAUSED, Campaigns::STATUS_SENT, Campaigns::STATUS_CANCELLED );
		if ( ! in_array( $status, $statuses, true ) ) {
			return McpHelper::error( 'invalid_param', 'Unknown campaign status.', array( 'field' => 'status', 'allowed' => $statuses ) );
		}

		if ( ! Catalog::can_list() ) {
			return McpHelper::error( 'forbidden', 'You cannot list campaigns.', array(), false, 403 );
		}

		$args = Catalog::query_args( $status, $search ) + array(
			'posts_per_page'         => -1,
			'orderby'                => array( 'date' => 'DESC', 'ID' => 'DESC' ),
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);

		$campaigns = array_values(
			array_filter(
				( new \WP_Query( $args ) )->posts,
				static fn( \WP_Post $post ): bool => current_user_can( 'edit_post', $post->ID )
			)
		);

		$total   = count( $campaigns );
		$offset  = min( $page - 1, $total ) * $per_page;
		$visible = array_slice( $campaigns, $offset, $per_page );
		update_meta_cache( 'post', wp_list_pluck( $visible, 'ID' ) );

		return array(
			'items'    => array_map( array( self::class, 'shapeList' ), $visible ),
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'pages'    => (int) ceil( $total / $per_page ),
		);
	}

	/**
	 * Get one campaign.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function getCampaign( array $params ) {
		$id = McpHelper::required_id( $params, 'id' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$post = McpHelper::campaign( $id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$state = Campaigns::state( $id );
		$draft = Campaigns::state( $id ) === Campaigns::STATUS_DRAFT ? Campaigns::draft( $post ) : null;

		$out = array(
			'campaign' => self::shapeList( $post ),
			'state'    => $state,
			'status_label' => Campaigns::status_label( $state ),
		);

		if ( null !== $draft ) {
			$out['draft']     = $draft;
			$out['revision']  = Campaigns::revision( $draft );
			$out['sendable']  = Settings::bool( 'email_sending_enabled' );
		}

		$snapshot = Campaigns::template( $id );
		if ( $snapshot ) {
			$out['snapshot'] = array(
				'subject'   => (string) ( $snapshot['subject'] ?? '' ),
				'preheader' => (string) ( $snapshot['preheader'] ?? '' ),
				'content'   => (string) ( $snapshot['content'] ?? '' ),
			);
		}

		return $out;
	}

	/**
	 * Create or update a draft campaign.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function upsertCampaign( array $params ) {
		$id = McpHelper::integer( $params, 'id', 0, 0 );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		if ( $id > 0 ) {
			if ( ! empty( $params['template_id'] ) ) {
				return McpHelper::error( 'invalid_param', 'template_id is only accepted when creating a campaign.', array( 'field' => 'template_id' ) );
			}

			$post = McpHelper::campaign( $id );
			if ( is_wp_error( $post ) ) {
				return $post;
			}

			if ( Campaigns::STATUS_DRAFT !== Campaigns::state( $id ) ) {
				return McpHelper::error( 'campaign_state', 'Only draft campaigns can be edited.', array( 'state' => Campaigns::state( $id ) ), false, 409 );
			}

			$revision = McpHelper::string( $params, 'revision', '' );
			if ( is_wp_error( $revision ) ) {
				return $revision;
			}

			$draft = Campaigns::draft( $post );
			if ( '' === $revision || ! hash_equals( Campaigns::revision( $draft ), $revision ) ) {
				return McpHelper::error( 'revision_mismatch', 'The campaign changed. Read it again before updating.', array( 'field' => 'revision' ), false, 409 );
			}

			$merged = self::merge( $draft, $params );
			if ( is_wp_error( $merged ) ) {
				return $merged;
			}

			$saved = Campaigns::save( $id, $merged, $revision );
			if ( is_wp_error( $saved ) ) {
				return McpHelper::from_wp_error( $saved, 422 );
			}

			$fresh = Campaigns::get( $id );

			return array(
				'created'  => false,
				'campaign' => self::shapeList( $fresh ),
				'draft'    => Campaigns::draft( $fresh ),
				'revision' => Campaigns::revision( Campaigns::draft( $fresh ) ),
			);
		}

		$title = McpHelper::string( $params, 'title', '' );
		if ( is_wp_error( $title ) ) {
			return $title;
		}

		if ( '' === $title ) {
			return McpHelper::error( 'invalid_param', 'title is required when creating a campaign.', array( 'field' => 'title' ) );
		}

		$mode     = McpHelper::string( $params, 'mode', Campaigns::MODE_BLOCKS );
		$template = McpHelper::integer( $params, 'template_id', 0, 0 );
		$patch    = self::merge( array(), $params );

		foreach ( array( $mode, $template, $patch ) as $value ) {
			if ( is_wp_error( $value ) ) {
				return $value;
			}
		}

		if ( ! in_array( $mode, array( Campaigns::MODE_BLOCKS, Campaigns::MODE_HTML ), true ) ) {
			return McpHelper::error( 'invalid_param', 'mode must be blocks or html.', array( 'field' => 'mode' ) );
		}

		$patch['title'] = $title;
		$created = Campaigns::create_draft( $title, $mode, $template, '', '', $patch );
		if ( is_wp_error( $created ) ) {
			return McpHelper::from_wp_error( $created, 422 );
		}

		$fresh = Campaigns::get( (int) $created );

		return array(
			'created'  => true,
			'campaign' => self::shapeList( $fresh ),
			'draft'    => Campaigns::draft( $fresh ),
			'revision' => Campaigns::revision( Campaigns::draft( $fresh ) ),
		);
	}

	/**
	 * Render a draft and return the review token.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function previewCampaign( array $params ) {
		$id = McpHelper::required_id( $params, 'id' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$post = McpHelper::campaign( $id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( Campaigns::STATUS_DRAFT !== Campaigns::state( $id ) ) {
			return McpHelper::error( 'campaign_state', 'Only a draft can be previewed for sending.', array( 'state' => Campaigns::state( $id ) ), false, 409 );
		}

		$revision = McpHelper::string( $params, 'revision', Campaigns::revision( Campaigns::draft( $post ) ) );
		if ( is_wp_error( $revision ) ) {
			return $revision;
		}

		$review = ( new Delivery() )->review( $post, $revision );
		if ( is_wp_error( $review ) ) {
			return McpHelper::from_wp_error( $review, 422 );
		}

		$snapshot = is_array( $review['snapshot'] ?? null ) ? $review['snapshot'] : array();

		return array(
			'id'        => $id,
			'revision'  => $revision,
			'html'      => (string) ( $snapshot['content'] ?? '' ),
			'subject'   => (string) ( $snapshot['subject'] ?? '' ),
			'count'     => (int) ( $review['count'] ?? 0 ),
			'review_token' => (string) ( $review['token'] ?? '' ),
			'ready'     => (bool) ( $review['ready'] ?? false ),
			'sender'    => (string) ( $review['sender'] ?? '' ),
			'audience'  => $review['audience'] ?? array(),
			'sample'    => $review['sample'] ?? array(),
			'sendable'  => Settings::bool( 'email_sending_enabled' ),
		);
	}

	/**
	 * Move a campaign through its delivery state machine.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function changeStatus( array $params ) {
		$id = McpHelper::required_id( $params, 'id' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$action = McpHelper::string( $params, 'action', '' );
		if ( is_wp_error( $action ) ) {
			return $action;
		}

		$actions = array( 'send', 'schedule', 'pause', 'resume', 'unschedule', 'cancel' );
		if ( ! in_array( $action, $actions, true ) ) {
			return McpHelper::error( 'invalid_param', 'Unknown campaign action.', array( 'field' => 'action', 'allowed' => $actions ) );
		}

		$post = McpHelper::campaign( $id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( empty( $params['confirm'] ) || true !== $params['confirm'] ) {
			return McpHelper::error( 'confirm_required', 'Set confirm=true to change a campaign status.', array( 'field' => 'confirm' ) );
		}

		$delivery = new Delivery();

		if ( 'send' === $action || 'schedule' === $action ) {
			$token = McpHelper::string( $params, 'review_token', '' );
			if ( is_wp_error( $token ) ) {
				return $token;
			}

			if ( '' === $token ) {
				return McpHelper::error( 'review_required', 'Preview the campaign and pass its token.', array( 'field' => 'review_token' ) );
			}

			$schedule = '';
			$end      = '';

			if ( 'schedule' === $action ) {
				$schedule = McpHelper::string( $params, 'schedule_at', '' );
				$end      = McpHelper::string( $params, 'schedule_end', '' );
				if ( is_wp_error( $schedule ) ) {
					return $schedule;
				}
				if ( is_wp_error( $end ) ) {
					return $end;
				}

				$schedule = McpHelper::schedule_datetime( $schedule, 'schedule_at' );
				if ( is_wp_error( $schedule ) ) {
					return $schedule;
				}

				if ( '' !== $end ) {
					$end = McpHelper::schedule_datetime( $end, 'schedule_end' );
					if ( is_wp_error( $end ) ) {
						return $end;
					}
				}
			}

			$result = $delivery->confirm( $id, $token, $schedule, $end );
		} else {
			$result = $delivery->transition( $id, $action );
		}

		if ( is_wp_error( $result ) ) {
			return McpHelper::from_wp_error( $result, 409 );
		}

		$state = Campaigns::state( $id );

		return array(
			'id'           => $id,
			'action'       => $action,
			'state'        => $state,
			'status_label' => Campaigns::status_label( $state ),
		);
	}

	/**
	 * Queue one test email.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function sendTestEmail( array $params ) {
		$id = McpHelper::required_id( $params, 'id' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$email = McpHelper::string( $params, 'email', '', 191 );
		if ( is_wp_error( $email ) ) {
			return $email;
		}

		if ( ! is_email( $email ) ) {
			return McpHelper::error( 'invalid_param', 'A valid test recipient is required.', array( 'field' => 'email' ) );
		}

		if ( empty( $params['confirm'] ) || true !== $params['confirm'] ) {
			return McpHelper::error( 'confirm_required', 'Set confirm=true to send a test email.', array( 'field' => 'confirm' ) );
		}

		$post = McpHelper::campaign( $id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$result = ( new Delivery() )->test( $post, $email );
		if ( is_wp_error( $result ) ) {
			return McpHelper::from_wp_error( $result, 422 );
		}

		return array(
			'queued' => true,
			'job'    => $result,
			'email'  => $email,
			'campaign_id' => $id,
		);
	}

	/**
	 * Merge a partial tool input over the stored draft.
	 *
	 * @param array<string, mixed> $draft  Stored draft.
	 * @param array<string, mixed> $params Tool params.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function merge( array $draft, array $params ) {
		$fields = array( 'title', 'mode', 'html', 'blocks', 'subject', 'preheader', 'from_name', 'from_address', 'reply_to', 'footer_text' );

		foreach ( $fields as $field ) {
			if ( ! array_key_exists( $field, $params ) ) {
				continue;
			}

			if ( ! is_scalar( $params[ $field ] ) ) {
				return McpHelper::error( 'invalid_param', sprintf( '"%s" must be a string.', $field ), array( 'field' => $field ) );
			}

			$draft[ $field ] = (string) $params[ $field ];
		}

		foreach ( array( 'audience', 'ab', 'tracking', 'utm', 'design' ) as $field ) {
			if ( ! array_key_exists( $field, $params ) ) {
				continue;
			}

			if ( ! is_array( $params[ $field ] ) ) {
				return McpHelper::error( 'invalid_param', sprintf( '"%s" must be an object.', $field ), array( 'field' => $field ) );
			}

			$draft[ $field ] = array_replace( $draft[ $field ] ?? array(), $params[ $field ] );
		}

		return $draft;
	}

	/**
	 * Compact campaign shape.
	 *
	 * @param \WP_Post|null $post Campaign post.
	 * @return array<string, mixed>
	 */
	private static function shapeList( ?\WP_Post $post ): array {
		if ( ! $post ) {
			return array();
		}

		$id    = (int) $post->ID;
		$state = Campaigns::state( $id );
		$draft = Campaigns::STATUS_DRAFT === $state ? Campaigns::draft( $post ) : array();

		return array(
			'id'           => $id,
			'title'        => (string) $post->post_title,
			'state'        => $state,
			'status_label' => Campaigns::status_label( $state ),
			'mode'         => (string) ( $draft['mode'] ?? get_post_meta( $id, Campaigns::META_MODE, true ) ),
			'subject'      => (string) ( $draft['subject'] ?? get_post_meta( $id, Campaigns::META_SUBJECT, true ) ),
			'schedule'     => (string) get_post_meta( $id, Campaigns::META_SCHEDULE, true ),
			'finished'     => (string) get_post_meta( $id, Campaigns::META_SENT_AT, true ),
			'created_at'   => (string) $post->post_date_gmt,
			'updated_at'   => (string) $post->post_modified_gmt,
		);
	}
}
