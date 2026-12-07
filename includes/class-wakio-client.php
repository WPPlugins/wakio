<?php

namespace Wakio;

defined( 'ABSPATH' ) || exit;

class Client {

	const API_BASE          = 'https://api.wakio.net';
	const TIMEOUT           = 10;
	const MAX_DETAIL_LENGTH = 200;

	private $api_key;

	public function __construct( $api_key ) {
		$this->api_key = $api_key;
	}

	public function post_email( array $request ) {
		$body = wp_json_encode( $request );
		if ( false === $body ) {
			throw new Refusal(
				'wakio_unencodable_message',
				'Wakio could not turn this message into JSON, so it was not sent. Something in it is not valid UTF-8.'
			);
		}

		$response = wp_remote_post(
			$this->endpoint( '/v1/emails' ),
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $this->api_key,
					'Content-Type'  => 'application/json',
				),
				'body'        => $body,
			)
		);

		return self::interpret_remote( $response );
	}

	public function get_sending_identities() {
		$response = wp_remote_get(
			$this->endpoint( '/v1/sending-identities' ),
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => array( 'Authorization' => 'Bearer ' . $this->api_key ),
			)
		);

		$body = self::body_of( $response );

		$decoded = json_decode( $body['body'], true );
		if ( 200 !== $body['status'] || ! is_array( $decoded ) || ! isset( $decoded['sending_identities'] ) ) {
			self::refuse_status( $body['status'], $body['body'] );
			throw new Refusal(
				'wakio_unreadable_response',
				sprintf(
					'Wakio answered %1$d with a body this plugin cannot read: %2$s',
					(int) $body['status'],
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- refusals stay raw for the log; the two boundaries that render one escape it.
					self::excerpt( $body['body'] )
				)
			);
		}

		return self::map_identities( $decoded['sending_identities'] );
	}

	public static function map_identities( $entries ) {
		if ( ! is_array( $entries ) ) {
			return array();
		}

		$identities = array();
		foreach ( $entries as $identity ) {
			if ( ! is_array( $identity ) || ! isset( $identity['domain'] ) ) {
				continue;
			}

			$identities[] = array(
				'domain'              => (string) $identity['domain'],
				'sendable'            => ! empty( $identity['sendable'] ),
				'verification_status' => isset( $identity['verification_status'] )
					? (string) $identity['verification_status']
					: 'unknown',
			);
		}

		return $identities;
	}

	public static function excerpt( $body ) {
		$collapsed = trim( preg_replace( '/\s+/', ' ', (string) $body ) );

		if ( strlen( $collapsed ) <= self::MAX_DETAIL_LENGTH ) {
			return $collapsed;
		}

		// mb_strcut bounds bytes like substr but never cuts a character in half, which would
		// put invalid UTF-8 into an admin notice esc_html() then drops whole.
		$truncated = function_exists( 'mb_strcut' )
			? mb_strcut( $collapsed, 0, self::MAX_DETAIL_LENGTH, 'UTF-8' )
			: substr( $collapsed, 0, self::MAX_DETAIL_LENGTH );

		return $truncated . ' [truncated]';
	}

	public static function interpret( $status, $body ) {
		self::refuse_status( $status, $body );

		$decoded = json_decode( $body, true );
		if ( ! is_array( $decoded ) ) {
			throw new Refusal(
				'wakio_unreadable_response',
				sprintf(
					'Wakio answered %1$d with a body this plugin cannot read: %2$s',
					(int) $status,
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- refusals stay raw for the log; the two boundaries that render one escape it.
					self::excerpt( $body )
				)
			);
		}

		if ( isset( $decoded['id'] ) ) {
			if ( isset( $decoded['status'] ) && 'suppressed' === $decoded['status'] ) {
				throw new Refusal( 'wakio_all_suppressed', 'Wakio accepted no recipient. The address was suppressed.' );
			}

			return array(
				'accepted'   => 1,
				'suppressed' => array(),
			);
		}

		if ( ! isset( $decoded['deliveries'] ) || ! is_array( $decoded['deliveries'] ) ) {
			throw new Refusal(
				'wakio_unreadable_response',
				sprintf(
					'Wakio answered %1$d with a body naming no delivery: %2$s',
					(int) $status,
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- refusals stay raw for the log; the two boundaries that render one escape it.
					self::excerpt( $body )
				)
			);
		}

		$accepted   = 0;
		$suppressed = array();

		foreach ( $decoded['deliveries'] as $delivery ) {
			if ( ! is_array( $delivery ) ) {
				throw new Refusal(
					'wakio_unreadable_response',
					sprintf(
						'Wakio answered %1$d with a delivery entry this plugin cannot read: %2$s',
						(int) $status,
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- refusals stay raw for the log; the two boundaries that render one escape it.
						self::excerpt( $body )
					)
				);
			}

			$delivery_status = isset( $delivery['status'] ) ? (string) $delivery['status'] : '';

			if ( 'suppressed' === $delivery_status ) {
				$suppressed[] = isset( $delivery['email'] ) ? (string) $delivery['email'] : '(unnamed)';
				continue;
			}

			++$accepted;
		}

		if ( 0 === $accepted ) {
			throw new Refusal(
				'wakio_all_suppressed',
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- refusals stay raw for the log; the two boundaries that render one escape it.
				sprintf( 'Wakio accepted no recipient. Every address was suppressed: %s', implode( ', ', $suppressed ) )
			);
		}

		return array(
			'accepted'   => $accepted,
			'suppressed' => $suppressed,
		);
	}

	private static function refuse_status( $status, $body ) {
		if ( $status >= 200 && $status <= 299 ) {
			return;
		}

		if ( $status >= 300 && $status <= 399 ) {
			throw new Refusal(
				'wakio_redirected',
				sprintf( 'Wakio answered %d, a redirect this plugin does not follow because it would carry your API key along. The message was not sent. Something between this site and the Wakio API is rewriting the request.', (int) $status )
			);
		}

		$decoded = json_decode( $body, true );
		$decoded = is_array( $decoded ) ? $decoded : array();
		$error   = isset( $decoded['error'] ) ? (string) $decoded['error'] : '';

		if ( 401 === $status ) {
			throw new Refusal(
				'wakio_invalid_api_key',
				'Wakio did not accept this API key. Create a new one at https://wakio.net/api-keys and paste it into Settings → Wakio Email.'
			);
		}

		if ( 402 === $status && 'limit_reached' === $error ) {
			$reason = isset( $decoded['reason'] ) ? ': ' . self::excerpt( (string) $decoded['reason'] ) : '';

			throw new Refusal(
				'wakio_limit_reached',
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- refusals stay raw for the log; the two boundaries that render one escape it.
				sprintf( 'Wakio refused this email because the plan has reached its limit%s. See https://wakio.net/billing.', $reason )
			);
		}

		if ( 402 === $status ) {
			$reason = isset( $decoded['reason'] ) ? (string) $decoded['reason'] : 'billing is unsettled';

			throw new Refusal(
				'wakio_not_entitled',
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- refusals stay raw for the log; the two boundaries that render one escape it.
				sprintf( 'Wakio will not send until billing is settled: %s. Fix it at https://wakio.net/billing.', $reason )
			);
		}

		// Gated on the server's own marker, not on the status: an intermediary's 403 is a WAF or
		// a proxy ACL, and telling the owner their account is suspended would send them to
		// support about something that never happened.
		if ( 403 === $status && 'account_suspended' === $error ) {
			$reason = (string) ( $decoded['detail'] ?? '' );

			throw new Refusal(
				'wakio_account_suspended',
				sprintf(
					'Wakio has suspended this account, so nothing will send until that is settled: %s. Get in touch with Wakio to have it reviewed.',
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- refusals stay raw for the log; the two boundaries that render one escape it.
					self::excerpt( '' === $reason ? $body : $reason )
				)
			);
		}

		if ( 403 === $status && 'from_not_allowed' === $error ) {
			throw new Refusal(
				'wakio_from_not_allowed',
				"This API key is limited to one brand, and the From address is not on that brand's sending domains. Use a From address on one of them, or create a key for the whole account at https://wakio.net/api-keys."
			);
		}

		if ( 403 === $status && 'transactional_paused' === $error ) {
			throw new Refusal(
				'wakio_transactional_paused',
				'Wakio has paused email from this account to protect delivery, so nothing will send until it is resumed. Email hello@wakio.net and Wakio will help resume it.'
			);
		}

		if ( 'no_verified_sending_domain' === $error ) {
			throw new Refusal(
				'wakio_unverified_domain',
				'The From address does not belong to a verified Wakio sending domain. Check it at https://wakio.net/sending-identities.'
			);
		}

		if ( $status >= 400 && $status <= 499 ) {
			$detail = self::excerpt( isset( $decoded['detail'] ) ? (string) $decoded['detail'] : $body );

			throw new Refusal(
				'wakio_request_refused',
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- refusals stay raw for the log; the two boundaries that render one escape it.
				sprintf( 'Wakio refused this message: %s', $detail )
			);
		}

		throw new Refusal(
			'wakio_unreachable',
			sprintf( 'Wakio answered %d. The message was not sent.', (int) $status )
		);
	}

	private static function interpret_remote( $response ) {
		$body = self::body_of( $response );

		return self::interpret( $body['status'], $body['body'] );
	}

	private static function body_of( $response ) {
		if ( is_wp_error( $response ) ) {
			throw new Refusal(
				'wakio_unreachable',
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- refusals stay raw for the log; the two boundaries that render one escape it.
				sprintf( 'Wakio could not be reached: %s', $response->get_error_message() )
			);
		}

		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => (string) wp_remote_retrieve_body( $response ),
		);
	}

	private function endpoint( $path ) {
		$base = rtrim( (string) apply_filters( 'wakio_api_base', self::API_BASE ), '/' );

		if ( ! preg_match( '#^(https://|http://(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$)#', $base ) ) {
			throw new Refusal(
				'wakio_insecure_api_base',
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- refusals stay raw for the log; the two boundaries that render one escape it.
				sprintf( 'The Wakio API address must start with https://, or your API key would travel unencrypted. The wakio_api_base filter set it to %s. The message was not sent.', self::excerpt( $base ) )
			);
		}

		return $base . $path;
	}
}
