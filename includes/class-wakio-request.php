<?php

namespace Wakio;

defined( 'ABSPATH' ) || exit;

class Request {

	const MAX_RECIPIENTS       = 50;
	const MAX_ATTACHMENT_BYTES = 10485760;

	const IGNORABLE_HEADERS = array(
		'x-mailer',
		'message-id',
		'date',
		'mime-version',
		'content-transfer-encoding',
	);

	const PASSED_HEADERS = array(
		'list-unsubscribe'      => 'List-Unsubscribe',
		'list-unsubscribe-post' => 'List-Unsubscribe-Post',
	);

	public static function build( array $atts, array $resolved ) {
		$headers = isset( $atts['headers'] ) ? $atts['headers'] : array();
		$parsed  = self::parse_headers( $headers );

		self::refuse_unsupported( $parsed['unsupported'] );

		$to  = self::normalise_recipients( isset( $atts['to'] ) ? $atts['to'] : array(), false );
		$cc  = self::normalise_recipients( $parsed['cc'], false );
		$bcc = self::normalise_recipients( $parsed['bcc'], false );

		self::check_recipient_count( array_merge( $to, $cc, $bcc ) );

		$request = array(
			'to'      => $to,
			'from'    => $resolved['from'],
			'subject' => isset( $atts['subject'] ) ? (string) $atts['subject'] : '',
		);

		if ( ! empty( $cc ) ) {
			$request['cc'] = $cc;
		}

		if ( ! empty( $bcc ) ) {
			$request['bcc'] = $bcc;
		}

		$reply_to = self::normalise_recipients( $parsed['reply_to'], true );
		if ( ! empty( $reply_to ) ) {
			$request['reply_to'] = $reply_to;
		}

		$message = isset( $atts['message'] ) ? (string) $atts['message'] : '';
		if ( 'text/html' === $resolved['content_type'] ) {
			$request['html'] = $message;
		} else {
			$request['text'] = $message;
		}

		$passed = self::single_values( $parsed['passed'] );
		if ( ! empty( $passed ) ) {
			$request['headers'] = $passed;
		}

		$metadata = self::decode_metadata( $parsed['metadata'] );
		if ( ! empty( $metadata ) ) {
			$request['metadata'] = $metadata;
		}

		$attachments = self::encode_attachments( $resolved['attachments'] );
		if ( ! empty( $attachments ) ) {
			$request['attachments'] = $attachments;
		}

		return $request;
	}

	private static function single_values( array $passed ) {
		$single = array();
		foreach ( $passed as $name => $values ) {
			if ( count( $values ) > 1 ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the name is one of PASSED_HEADERS.
				throw new Refusal( 'wakio_repeated_header', sprintf( 'Wakio cannot send a message that sets %s more than once.', $name ) );
			}

			$single[ $name ] = $values[0];
		}

		return $single;
	}

	private static function decode_metadata( $raw ) {
		if ( null === $raw ) {
			return null;
		}

		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) || ( array_values( $decoded ) === $decoded && array() !== $decoded ) || array_filter( $decoded, 'is_string' ) !== $decoded ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( sprintf( 'Wakio dropped the X-Wakio-Metadata header because it is not a JSON object with string values (%d bytes)', strlen( $raw ) ) );
			return null;
		}

		return $decoded;
	}

	public static function refuse_unsupported( array $unsupported ) {
		$ignorable = self::IGNORABLE_HEADERS;
		if ( function_exists( 'apply_filters' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- prefixed already.
			$ignorable = (array) apply_filters( 'wakio_ignorable_headers', self::IGNORABLE_HEADERS );
		}

		$ignorable = array_map( 'strtolower', $ignorable );

		$carried = array();
		foreach ( $unsupported as $name ) {
			if ( ! in_array( strtolower( $name ), $ignorable, true ) ) {
				$carried[] = $name;
			}
		}

		if ( empty( $carried ) ) {
			return;
		}

		throw new Refusal(
			'wakio_unsupported_header',
			sprintf(
				'Wakio cannot carry these headers, so the message was not sent: %s. If losing them is acceptable, add them to the wakio_ignorable_headers filter.',
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- refusals stay raw for the log; the two boundaries that render one escape it.
				implode( ', ', $carried )
			)
		);
	}

	public static function split_from( $value ) {
		$value  = (string) $value;
		$marker = strpos( $value, '<' );

		if ( false === $marker ) {
			return array(
				'name'    => '',
				'address' => trim( $value ),
			);
		}

		return array(
			'name'    => $marker > 0 ? trim( str_replace( '"', '', substr( $value, 0, $marker ) ) ) : '',
			'address' => trim( str_replace( '>', '', substr( $value, $marker + 1 ) ) ),
		);
	}

	public static function compose_from( $name, $address ) {
		$name    = trim( (string) $name );
		$address = trim( (string) $address );

		if ( '' === $name ) {
			return $address;
		}

		// TransactionalSend::parse_from reads an unquoted comma in a display name as two addresses.
		if ( preg_match( '/[()<>\[\]:;@\\\\,."]/', $name ) ) {
			return sprintf( '"%1$s" <%2$s>', addcslashes( $name, '"\\' ), $address );
		}

		return sprintf( '%1$s <%2$s>', $name, $address );
	}

	// Wakio takes `Name <address>` on to, cc and bcc, and bare addresses only on reply_to.
	private static function normalise_recipients( $value, $bare ) {
		$entries = is_array( $value ) ? $value : self::split_addresses( (string) $value );

		$recipients = array();
		foreach ( $entries as $entry ) {
			$entry = trim( (string) $entry );
			$entry = $bare ? self::bare_address( $entry ) : self::named_recipient( $entry );
			if ( '' !== $entry ) {
				$recipients[] = $entry;
			}
		}

		return $recipients;
	}

	// Requoted the way compose_from quotes a sender, so a name WordPress hands over as typed
	// ("Bob [Admin]", "Re: Bob") still parses. A name Wakio would refuse falls back to the bare
	// address, which is what 0.1.0 sent: 200 characters is the API's limit, and an encoded word
	// would be decoded twice.
	private static function named_recipient( $entry ) {
		$address = self::bare_address( $entry );
		if ( $address === $entry ) {
			return $entry;
		}

		$name   = self::split_from( $entry )['name'];
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $name, 'UTF-8' ) : strlen( $name );
		if ( $length > 200 || false !== strpos( $name, '=?' ) ) {
			return $address;
		}

		return self::compose_from( $name, $address );
	}

	private static function bare_address( $entry ) {
		if ( 1 !== preg_match_all( '/<[^<>]*>/', $entry ) ) {
			return $entry;
		}

		if ( preg_match( '/<([^<>]*)>\s*$/', $entry, $matches ) && '' !== trim( $matches[1] ) ) {
			return trim( $matches[1] );
		}

		return $entry;
	}

	private static function check_recipient_count( array $recipients ) {
		$seen = array();
		foreach ( $recipients as $recipient ) {
			$seen[ strtolower( self::bare_address( $recipient ) ) ] = true;
		}

		$distinct = count( $seen );

		if ( 0 === $distinct ) {
			throw new Refusal( 'wakio_no_recipients', 'Wakio was handed a message naming no recipient.' );
		}

		if ( $distinct > self::MAX_RECIPIENTS ) {
			throw new Refusal(
				'wakio_too_many_recipients',
				sprintf(
					'Wakio accepts at most %1$d recipients in one message, counting To, Cc and Bcc together. This one names %2$d.',
					(int) self::MAX_RECIPIENTS,
					(int) $distinct
				)
			);
		}
	}

	public static function refuse_oversized( $bytes ) {
		if ( $bytes <= self::MAX_ATTACHMENT_BYTES ) {
			return;
		}

		throw new Refusal(
			'wakio_attachments_too_large',
			sprintf(
				'Wakio accepts at most %1$s MB of attachments in one message. This one carries %2$s MB.',
				(float) self::megabytes( self::MAX_ATTACHMENT_BYTES ),
				(float) self::megabytes( $bytes )
			)
		);
	}

	private static function megabytes( $bytes ) {
		return ceil( $bytes / 1048576 * 10 ) / 10;
	}

	private static function encode_attachments( array $attachments ) {
		$bytes = 0;
		foreach ( $attachments as $attachment ) {
			$bytes += strlen( $attachment['content'] );
		}

		self::refuse_oversized( $bytes );

		$encoded = array();
		foreach ( $attachments as $attachment ) {
			$encoded[] = array(
				'filename'     => $attachment['filename'],
				'content_type' => $attachment['content_type'],
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the API takes attachments as base64.
				'content'      => base64_encode( $attachment['content'] ),
			);
		}

		return $encoded;
	}

	public static function attachment_pairs( $attachments ) {
		if ( ! is_array( $attachments ) ) {
			$attachments = explode( "\n", str_replace( "\r\n", "\n", (string) $attachments ) );
		}

		$pairs = array();
		foreach ( $attachments as $key => $path ) {
			$path = trim( (string) $path );
			if ( '' === $path ) {
				continue;
			}

			$pairs[] = array(
				'filename' => is_string( $key ) ? $key : basename( $path ),
				'path'     => $path,
			);
		}

		return $pairs;
	}

	public static function parse_headers( $headers ) {
		$parsed = array(
			'from'         => null,
			'cc'           => array(),
			'bcc'          => array(),
			'reply_to'     => array(),
			'content_type' => null,
			'charset'      => null,
			'metadata'     => null,
			'passed'       => array(),
			'unsupported'  => array(),
		);

		foreach ( self::lines( $headers ) as $line ) {
			if ( false === strpos( $line, ':' ) ) {
				continue;
			}

			list( $name, $value ) = explode( ':', trim( $line ), 2 );

			$name      = trim( $name );
			$lowercase = strtolower( $name );
			$value     = trim( $value );

			switch ( $lowercase ) {
				case 'from':
					$parsed['from'] = $value;
					break;
				case 'cc':
				case 'bcc':
					$parsed[ $lowercase ] = array_merge( $parsed[ $lowercase ], self::split_addresses( $value ) );
					break;
				case 'reply-to':
					$parsed['reply_to'] = array_merge( $parsed['reply_to'], self::split_addresses( $value ) );
					break;
				case 'x-wakio-metadata':
					$parsed['metadata'] = $value;
					break;
				case 'content-type':
					list( $parsed['content_type'], $parsed['charset'] ) = self::split_content_type( $value );
					break;
				default:
					if ( isset( self::PASSED_HEADERS[ $lowercase ] ) ) {
						$parsed['passed'][ self::PASSED_HEADERS[ $lowercase ] ][] = $value;
					} else {
						$parsed['unsupported'][] = $name;
					}
					break;
			}
		}

		return $parsed;
	}

	private static function lines( $headers ) {
		$joined = is_array( $headers ) ? implode( "\n", $headers ) : (string) $headers;

		$normalised = str_replace( array( "\r\n", "\r" ), "\n", $joined );
		$unfolded   = preg_replace( '/\n[ \t]+/', ' ', $normalised );

		return explode( "\n", $unfolded );
	}

	private static function split_addresses( $value ) {
		$addresses = array();
		$current   = '';
		$quoted    = false;

		$length = strlen( $value );
		for ( $i = 0; $i < $length; $i++ ) {
			$character = $value[ $i ];

			if ( '\\' === $character && $i + 1 < $length ) {
				$current .= $character . $value[ ++$i ];
				continue;
			}

			if ( '"' === $character ) {
				$quoted   = ! $quoted;
				$current .= $character;
				continue;
			}

			if ( ',' === $character && ! $quoted ) {
				$addresses[] = trim( $current );
				$current     = '';
				continue;
			}

			$current .= $character;
		}

		if ( $quoted ) {
			return self::split_on_every_comma( $value );
		}

		$addresses[] = trim( $current );

		return array_values( array_filter( $addresses, 'strlen' ) );
	}

	private static function split_on_every_comma( $value ) {
		$addresses = array_map( 'trim', explode( ',', $value ) );

		return array_values( array_filter( $addresses, 'strlen' ) );
	}

	private static function split_content_type( $value ) {
		if ( false === strpos( $value, ';' ) ) {
			return array( strtolower( trim( $value ) ), null );
		}

		list( $type, $parameters ) = explode( ';', $value, 2 );

		$charset = null;
		if ( preg_match( '/charset\s*=\s*([^;]+)/i', $parameters, $matches ) ) {
			$charset = trim( $matches[1], " \t\"'" );
		}

		return array( strtolower( trim( $type ) ), $charset );
	}
}
