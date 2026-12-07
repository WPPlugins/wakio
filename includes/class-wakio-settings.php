<?php

namespace Wakio;

defined( 'ABSPATH' ) || exit;

class Settings {

	const OPTION = 'wakio_settings';
	const PAGE   = 'wakio';

	// update_option() sanitizes, then hands a first-ever save to add_option(), which sanitizes
	// the same value again. The check behind this callback is a blocking HTTP request.
	private static $checked = false;

	public static function forget_check() {
		self::$checked = false;
	}

	public static function hook() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_wakio_test_email', array( __CLASS__, 'send_test_email' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WAKIO_PLUGIN_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function action_links( $links ) {
		array_unshift(
			$links,
			sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ),
				esc_html__( 'Settings', 'wakio' )
			)
		);

		return $links;
	}

	public static function current() {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'api_key'      => isset( $stored['api_key'] ) ? (string) $stored['api_key'] : '',
			'from_address' => isset( $stored['from_address'] ) ? (string) $stored['from_address'] : '',
			'from_name'    => isset( $stored['from_name'] ) ? (string) $stored['from_name'] : '',
		);
	}

	public static function ready( array $settings ) {
		return '' !== $settings['api_key'] && '' !== $settings['from_address'];
	}

	public static function add_page() {
		add_options_page(
			__( 'Wakio Email', 'wakio' ),
			__( 'Wakio Email', 'wakio' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	public static function register() {
		register_setting(
			self::PAGE,
			self::OPTION,
			array( 'sanitize_callback' => array( __CLASS__, 'sanitise' ) )
		);
	}

	public static function sanitise( $input ) {
		$input = is_array( $input ) ? $input : array();
		$saved = self::current();

		$clean = array(
			'api_key'      => isset( $input['api_key'] ) ? trim( sanitize_text_field( $input['api_key'] ) ) : '',
			'from_address' => isset( $input['from_address'] ) ? sanitize_email( $input['from_address'] ) : '',
			'from_name'    => isset( $input['from_name'] ) ? sanitize_text_field( $input['from_name'] ) : '',
		);

		// An empty key field means the owner did not retype the one already stored.
		if ( '' === $clean['api_key'] ) {
			$clean['api_key'] = $saved['api_key'];
		}

		if ( self::$checked ) {
			return $clean;
		}

		self::$checked = true;

		if ( '' === $clean['api_key'] || '' === $clean['from_address'] ) {
			add_settings_error(
				self::OPTION,
				'wakio_incomplete',
				esc_html__( 'Add an API key and a From address, and Wakio is ready to send.', 'wakio' )
			);

			return $clean;
		}

		$refused = self::check_domain( $clean );
		if ( '' !== $refused ) {
			$clean['from_address'] = $saved['from_address'];

			// Only a key the API itself rejected. A network failure or unsettled billing
			// leaves a good key alone rather than making the owner paste it again.
			if ( 'wakio_invalid_api_key' === $refused ) {
				$clean['api_key'] = $saved['api_key'];
			}
		}

		return $clean;
	}

	// Escapes first, so anything a refusal carried is already inert, and only then links Wakio's
	// own URLs. A blanket make_clickable() would hand whatever answered the request a live link
	// on an admin screen, since settings_errors() prints this without escaping it again.
	public static function with_links( $message ) {
		return preg_replace(
			'#https://wakio\.net(?![a-z0-9.\-])[a-z0-9/\-]*#',
			'<a href="$0">$0</a>',
			esc_html( $message )
		);
	}

	private static function check_domain( array $clean ) {
		try {
			$identities = ( new Client( $clean['api_key'] ) )->get_sending_identities();
		} catch ( Refusal $refusal ) {
			// settings_errors() echoes the message into the page without escaping it, and a
			// refusal carries up to 200 bytes of whatever answered the request -- a proxy's
			// HTML error page as readily as Wakio's JSON. The log line keeps the raw text.
			add_settings_error( self::OPTION, $refusal->error_code(), self::with_links( $refusal->getMessage() ) );

			return $refusal->error_code();
		}

		$verdict = self::domain_verdict( $identities, $clean['from_address'] );

		if ( 'sendable' === $verdict['outcome'] ) {
			return '';
		}

		if ( 'not_sendable' === $verdict['outcome'] ) {
			add_settings_error(
				self::OPTION,
				'wakio_domain_not_sendable',
				self::with_links(
					sprintf(
						/* translators: 1: sending domain, 2: its verification status */
						__( 'Wakio cannot send from %1$s yet. Its status is %2$s. Finish it at https://wakio.net/sending-identities.', 'wakio' ),
						$verdict['domain'],
						$verdict['verification_status']
					)
				)
			);

			return 'wakio_domain_not_sendable';
		}

		add_settings_error(
			self::OPTION,
			'wakio_domain_unknown',
			self::with_links(
				sprintf(
					/* translators: %s: sending domain */
					__( '%s is not a Wakio sending domain on this account. Add it at https://wakio.net/sending-identities.', 'wakio' ),
					$verdict['domain']
				)
			)
		);

		return 'wakio_domain_unknown';
	}

	public static function domain_verdict( array $identities, $from_address ) {
		$at     = strrchr( (string) $from_address, '@' );
		$domain = false === $at ? '' : strtolower( substr( $at, 1 ) );

		foreach ( $identities as $identity ) {
			if ( ! isset( $identity['domain'] ) || strtolower( $identity['domain'] ) !== $domain ) {
				continue;
			}

			return array(
				'outcome'             => empty( $identity['sendable'] ) ? 'not_sendable' : 'sendable',
				'domain'              => $domain,
				'verification_status' => isset( $identity['verification_status'] )
					? (string) $identity['verification_status']
					: 'unknown',
			);
		}

		return array(
			'outcome'             => 'unknown_domain',
			'domain'              => $domain,
			'verification_status' => '',
		);
	}

	public static function render() {
		$settings = self::current();
		$has_key  = '' !== $settings['api_key'];

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$test = isset( $_GET['wakio_test'] ) ? sanitize_key( wp_unslash( $_GET['wakio_test'] ) ) : '';

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Wakio Email', 'wakio' ); ?></h1>

			<?php if ( 'sent' === $test ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Wakio sent the test email. Look for it in the inbox on your WordPress account.', 'wakio' ); ?></p>
				</div>
			<?php elseif ( 'failed' === $test ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php esc_html_e( 'That test did not go through. The reason is in the notice above, or in your site error log.', 'wakio' ); ?></p>
				</div>
			<?php elseif ( 'incomplete' === $test ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php esc_html_e( 'Add an API key and a From address before sending a test email.', 'wakio' ); ?></p>
				</div>
			<?php endif; ?>

			<form method="post" action="options.php">
				<?php settings_fields( self::PAGE ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">
							<label for="wakio_api_key"><?php esc_html_e( 'API key', 'wakio' ); ?></label>
						</th>
						<td>
							<input type="password" class="regular-text" id="wakio_api_key"
								name="<?php echo esc_attr( self::OPTION ); ?>[api_key]"
								autocomplete="off"
								placeholder="<?php echo $has_key ? esc_attr__( 'Saved. Leave blank to keep it.', 'wakio' ) : ''; ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="wakio_from_address"><?php esc_html_e( 'From address', 'wakio' ); ?></label>
						</th>
						<td>
							<input type="email" class="regular-text" id="wakio_from_address"
								name="<?php echo esc_attr( self::OPTION ); ?>[from_address]"
								value="<?php echo esc_attr( $settings['from_address'] ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="wakio_from_name"><?php esc_html_e( 'From name', 'wakio' ); ?></label>
						</th>
						<td>
							<input type="text" class="regular-text" id="wakio_from_name"
								name="<?php echo esc_attr( self::OPTION ); ?>[from_name]"
								value="<?php echo esc_attr( $settings['from_name'] ); ?>" />
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<?php if ( self::ready( $settings ) ) : ?>
				<h2><?php esc_html_e( 'Send a test email', 'wakio' ); ?></h2>
				<p><?php esc_html_e( 'It goes to the address on your WordPress account. This is the best way to know it works.', 'wakio' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="wakio_test_email" />
					<?php wp_nonce_field( 'wakio_test_email' ); ?>
					<?php submit_button( __( 'Send test email', 'wakio' ), 'secondary' ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function send_test_email() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wakio' ) );
		}

		check_admin_referer( 'wakio_test_email' );

		wp_safe_redirect(
			add_query_arg(
				'wakio_test',
				self::deliver_test_email(),
				admin_url( 'options-general.php?page=' . self::PAGE )
			)
		);
		exit;
	}

	public static function deliver_test_email() {
		if ( ! self::ready( self::current() ) ) {
			return 'incomplete';
		}

		$user = wp_get_current_user();
		$sent = wp_mail(
			$user->user_email,
			__( 'Wakio test email', 'wakio' ),
			__( 'Wakio sent this from your site. Nothing else needs doing.', 'wakio' )
		);

		return $sent ? 'sent' : 'failed';
	}
}
