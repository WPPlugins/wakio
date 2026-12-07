<?php

namespace Wakio;

defined( 'ABSPATH' ) || exit;

class Mailer {

	const NOTICE_OPTION = 'wakio_last_failure';

	public static function hook() {
		add_filter( 'pre_wp_mail', array( __CLASS__, 'pre_wp_mail' ), 10, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
	}

	public static function pre_wp_mail( $short_circuit, $atts ) {
		if ( null !== $short_circuit ) {
			return $short_circuit;
		}

		$settings = Settings::current();
		if ( ! Settings::ready( $settings ) ) {
			return null;
		}

		try {
			$request = Request::build( $atts, self::resolve( $atts, $settings ) );
			$client  = new Client( $settings['api_key'] );
			$result  = $client->post_email( $request );
		} catch ( Refusal $refusal ) {
			return self::fail( $refusal, $atts );
		}

		if ( ! empty( $result['suppressed'] ) ) {
			self::log( sprintf( 'Wakio suppressed %s', implode( ', ', $result['suppressed'] ) ) );
		}

		return true;
	}

	public static function resolve( array $atts, array $settings ) {
		$parsed = Request::parse_headers( isset( $atts['headers'] ) ? $atts['headers'] : array() );

		$header = Request::split_from( $parsed['from'] );

		$address = '' === $header['address'] ? $settings['from_address'] : $header['address'];
		$name    = '' === $header['name'] ? $settings['from_name'] : $header['name'];

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- wp_mail's own filter, not this plugin's to prefix.
		$address = trim( (string) apply_filters( 'wp_mail_from', $address ) );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- wp_mail's own filter, not this plugin's to prefix.
		$name = trim( (string) apply_filters( 'wp_mail_from_name', $name ) );

		if ( '' === $address ) {
			throw new Refusal(
				'wakio_no_from_address',
				'Wakio has no From address to send from. Set one under Settings → Wakio Email.'
			);
		}

		$content_type = null === $parsed['content_type'] ? 'text/plain' : $parsed['content_type'];
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- wp_mail's own filter, not this plugin's to prefix.
		$content_type = (string) apply_filters( 'wp_mail_content_type', $content_type );

		return array(
			'from'         => Request::compose_from( $name, $address ),
			'content_type' => $content_type,
			'attachments'  => self::read_attachments( isset( $atts['attachments'] ) ? $atts['attachments'] : array() ),
		);
	}

	public static function read_attachments( $attachments ) {
		$pairs = Request::attachment_pairs( $attachments );

		$bytes = 0;
		foreach ( $pairs as $pair ) {
			if ( ! is_readable( $pair['path'] ) ) {
				throw new Refusal(
					'wakio_unreadable_attachment',
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- refusals stay raw for the log; the two boundaries that render one escape it.
					sprintf( 'Wakio could not read the attachment at %s, so the message was not sent.', $pair['path'] )
				);
			}

			$bytes += (int) filesize( $pair['path'] );
		}

		Request::refuse_oversized( $bytes );

		$read = array();
		foreach ( $pairs as $pair ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$content = file_get_contents( $pair['path'] );
			if ( false === $content ) {
				throw new Refusal(
					'wakio_unreadable_attachment',
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- refusals stay raw for the log; the two boundaries that render one escape it.
					sprintf( 'Wakio could not read the attachment at %s, so the message was not sent.', $pair['path'] )
				);
			}

			// The path is the file; the filename is whatever the caller chose to call it. Either
			// can be the one without an extension, and wp_check_filetype only reads extensions.
			$filetype = wp_check_filetype( $pair['path'] );
			if ( empty( $filetype['type'] ) ) {
				$filetype = wp_check_filetype( $pair['filename'] );
			}

			$read[] = array(
				'filename'     => $pair['filename'],
				'content_type' => empty( $filetype['type'] ) ? 'application/octet-stream' : $filetype['type'],
				'content'      => $content,
			);
		}

		return $read;
	}

	private static function fail( Refusal $refusal, array $atts ) {
		self::log( $refusal->getMessage() );

		update_option(
			self::NOTICE_OPTION,
			array(
				'code'    => $refusal->error_code(),
				'message' => $refusal->getMessage(),
			),
			false
		);

		$data = array(
			'to'          => isset( $atts['to'] ) ? $atts['to'] : '',
			'subject'     => isset( $atts['subject'] ) ? $atts['subject'] : '',
			'message'     => isset( $atts['message'] ) ? $atts['message'] : '',
			'headers'     => isset( $atts['headers'] ) ? $atts['headers'] : '',
			'attachments' => isset( $atts['attachments'] ) ? $atts['attachments'] : array(),
		);

		// Listeners key on either the specific cause or on core's own literal code; WP_Error
		// carries both, and the first added is what get_error_code() answers.
		$error = new \WP_Error( $refusal->error_code(), $refusal->getMessage(), $data );
		$error->add( 'wp_mail_failed', $refusal->getMessage(), $data );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- wp_mail's own action, not this plugin's to prefix.
		do_action( 'wp_mail_failed', $error );

		return false;
	}

	private static function log( $message ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( $message );
	}

	public static function render_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$failure = get_option( self::NOTICE_OPTION );
		if ( ! is_array( $failure ) || empty( $failure['message'] ) ) {
			return;
		}

		delete_option( self::NOTICE_OPTION );

		printf(
			'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- with_links() escapes, then links Wakio's own URLs; it is the escaper here and SettingsLinksTest holds it to that.
			Settings::with_links( $failure['message'] )
		);
	}
}
