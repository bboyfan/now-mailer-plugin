<?php
/**
 * MCP settings, adapter detection, endpoint, and client snippets.
 *
 * The MCP surface is opt-in. Enabling exposes CRM data to an authenticated AI
 * client; retaining read-only mode keeps every write tool out of the server
 * until an administrator explicitly allows writes.
 *
 * @package NowCRM
 */

namespace NowCRM\MCP;

use NowCRM\Support\Capabilities;

defined( 'ABSPATH' ) || exit;

final class McpSettings {

	public const MIN_ADAPTER_VERSION = '0.5.0';

	public const ENABLED_OPTION = 'nowcrm_mcp_enabled';

	public const MODE_OPTION = 'nowcrm_mcp_mode';

	public const MODE_READ  = 'read';
	public const MODE_WRITE = 'write';

	/**
	 * Master switch.
	 */
	public static function enabled(): bool {
		return 'yes' === get_option( self::ENABLED_OPTION, 'no' );
	}

	/**
	 * Configured mode.
	 */
	public static function mode(): string {
		$mode = (string) get_option( self::MODE_OPTION, self::MODE_READ );

		return self::MODE_WRITE === $mode ? self::MODE_WRITE : self::MODE_READ;
	}

	/**
	 * Whether write tools may be registered.
	 */
	public static function writes_allowed(): bool {
		return self::enabled() && self::MODE_WRITE === self::mode();
	}

	/**
	 * Save the master switch.
	 */
	public static function set_enabled( bool $enabled ): void {
		update_option( self::ENABLED_OPTION, $enabled ? 'yes' : 'no', false );
	}

	/**
	 * Save the mode.
	 */
	public static function set_mode( string $mode ): void {
		$mode = self::MODE_WRITE === $mode ? self::MODE_WRITE : self::MODE_READ;
		update_option( self::MODE_OPTION, $mode, false );
	}

	/**
	 * Whether WordPress provides the Abilities API.
	 */
	public static function abilities_available(): bool {
		return function_exists( 'wp_register_ability' ) && function_exists( 'wp_register_ability_category' );
	}

	/**
	 * Whether the MCP Adapter is loaded.
	 *
	 * The adapter is a separate plugin. NOW does not bundle it, so a missing
	 * adapter is an expected state rather than a fatal error.
	 */
	public static function adapter_available(): bool {
		return self::abilities_available()
			&& version_compare( self::adapter_version(), self::MIN_ADAPTER_VERSION, '>=' )
			&& class_exists( '\WP\MCP\Core\McpAdapter' );
	}

	/**
	 * Loaded adapter version, if any.
	 */
	public static function adapter_version(): string {
		return defined( 'WP_MCP_VERSION' ) ? (string) WP_MCP_VERSION : '';
	}

	/**
	 * Whether the endpoint can currently be served.
	 */
	public static function endpoint_available(): bool {
		return self::enabled() && self::adapter_available();
	}

	/**
	 * Dedicated NOW MCP endpoint.
	 */
	public static function endpoint(): string {
		/**
		 * Filter the REST namespace used by the dedicated NOW MCP server.
		 *
		 * @param string $namespace REST namespace.
		 */
		$namespace = (string) apply_filters( 'nowcrm/mcp_server_namespace', 'nowmailer' );

		/**
		 * Filter the REST route used by the dedicated NOW MCP server.
		 *
		 * @param string $route REST route.
		 */
		$route = (string) apply_filters( 'nowcrm/mcp_server_route', 'mcp' );

		return get_rest_url( null, trailingslashit( $namespace ) . $route );
	}

	/**
	 * Number of tools the current mode exposes.
	 */
	public static function tool_count(): int {
		if ( ! self::enabled() ) {
			return 0;
		}

		return count( AbilitiesRegistrar::registered_names() );
	}

	/**
	 * WordPress Application Passwords screen.
	 */
	public static function app_passwords_url(): string {
		return admin_url( 'profile.php#application-passwords-section' );
	}

	/**
	 * Copy-paste client snippets. Credentials are placeholders only; the raw
	 * application password never reaches an option or a URL.
	 *
	 * @param string $client Client key.
	 * @return array{client: string, label: string, snippet: string, instructions: string}
	 */
	public static function client_snippet( string $client ): array {
		$endpoint = self::endpoint();
		$basic    = '<base64(username:application-password)>';

		switch ( $client ) {
			case 'cursor':
				$label    = 'Cursor';
				$snippet  = wp_json_encode(
					array(
						'mcpServers' => array(
							'nowmailer' => array(
								'url'     => $endpoint,
								'type'    => 'http',
								'headers' => array( 'Authorization' => 'Basic ' . $basic ),
							),
						),
					),
					JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
				);
				$instructions = __( '在 Cursor 的 Tools & MCP 新增 server，貼上這段 JSON，將 Basic 後面的 placeholder 換成 WordPress 使用者名稱與 Application Password 的 Base64。', 'now-mailer' );
				break;

			case 'codex':
				$label    = 'OpenAI Codex';
				$snippet  = sprintf(
					"Name:      NOW Mailer\nTransport: Streamable HTTP\nURL:       %s\nHeader:    Authorization: Basic %s",
					$endpoint,
					$basic
				);
				$instructions = __( '在 Codex 的 Settings → Connect to a custom MCP 使用 Streamable HTTP，填入 URL 與 Authorization header。', 'now-mailer' );
				break;

			case 'claude-desktop':
				$label    = 'Claude Desktop';
				$snippet  = wp_json_encode(
					array(
						'mcpServers' => array(
							'nowmailer' => array(
								'command' => 'npx',
								'args'    => array( '-y', '@automattic/mcp-wordpress-remote@latest' ),
								'env'     => array(
									'WP_API_URL'      => $endpoint,
									'WP_API_USERNAME' => '<your-username>',
									'WP_API_PASSWORD' => '<your-application-password>',
									'OAUTH_ENABLED'   => 'false',
								),
							),
						),
					),
					JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
				);
				$instructions = __( '貼進 claude_desktop_config.json 的 mcpServers，填入使用者名稱與 Application Password，然後完全關閉並重開 Claude Desktop。', 'now-mailer' );
				break;

			case 'generic':
				$label    = 'Generic MCP client';
				$snippet  = sprintf(
					"Endpoint: %s\nTransport: Streamable HTTP\nHeader:   Authorization: Basic %s",
					$endpoint,
					$basic
				);
				$instructions = __( '使用支援自訂 Authorization header 的 Streamable HTTP client，並以 WordPress Application Password 認證。', 'now-mailer' );
				break;

			case 'claude-code':
			default:
				$label    = 'Claude Code';
				$snippet  = sprintf(
					"claude mcp add \\\n  --transport http \\\n  nowmailer %s \\\n  --header \"Authorization: Basic %s\"",
					$endpoint,
					$basic
				);
				$instructions = __( '在終端機執行這段指令，將 Basic 後面的 placeholder 換成 WordPress 使用者名稱與 Application Password 的 Base64。', 'now-mailer' );
				break;
		}

		return array(
			'client'       => $client,
			'label'        => $label,
			'snippet'      => (string) $snippet,
			'instructions' => $instructions,
		);
	}

	/**
	 * Whether the current user may view or change MCP settings.
	 */
	public static function can_manage(): bool {
		return Capabilities::can_manage_settings();
	}
}
