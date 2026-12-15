<?php
/**
 * Minimal S3-compatible client (Signature V4) for Cloudflare R2 and friends.
 *
 * No AWS SDK: only cURL + HMAC hashing.
 *
 * @package BucketVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * S3-compatible storage client.
 */
final class Bucket_Vault_S3_Client {

	const PART_SIZE           = 8388608;  // 8 MiB.
	const MULTIPART_THRESHOLD = 16777216; // 16 MiB.
	const SERVICE             = 's3';

	private $endpoint;
	private $region;
	private $bucket;
	private $access_key;
	private $secret_key;

	/**
	 * Constructor.
	 *
	 * @param string $endpoint   Base URL, e.g. https://<account>.r2.cloudflarestorage.com.
	 * @param string $region     Signing region ("auto" for R2).
	 * @param string $bucket     Bucket name.
	 * @param string $access_key Access key id.
	 * @param string $secret_key Secret access key.
	 */
	public function __construct( $endpoint, $region, $bucket, $access_key, $secret_key ) {
		$this->endpoint   = untrailingslashit( trim( $endpoint ) );
		$this->region     = $region;
		$this->bucket     = trim( $bucket );
		$this->access_key = (string) $access_key;
		$this->secret_key = (string) $secret_key;
	}

	/**
	 * Bucket name.
	 *
	 * @return string
	 */
	public function bucket() {
		return $this->bucket;
	}

	/**
	 * Cheap connectivity/permission check.
	 *
	 * @return true|WP_Error
	 */
	public function test() {
		$response = $this->check( $this->request( 'GET', '', array( 'list-type' => '2', 'max-keys' => '1' ) ) );
		return is_wp_error( $response ) ? $response : true;
	}

	/**
	 * List every object under a prefix (paginated).
	 *
	 * @param string $prefix Prefix.
	 * @return array|WP_Error List of [key, size, last_modified, etag].
	 */
	public function list_objects( $prefix = '' ) {
		$objects = array();
		$token   = null;
		do {
			$query = array(
				'list-type' => '2',
				'max-keys'  => '1000',
			);
			if ( '' !== $prefix ) {
				$query['prefix'] = $prefix;
			}
			if ( null !== $token ) {
				$query['continuation-token'] = $token;
			}
			$response = $this->check( $this->request( 'GET', '', $query ) );
			if ( is_wp_error( $response ) ) {
				return $response;
			}
			$xml = $this->parse_xml( $response['body'] );
			if ( null === $xml ) {
				return new WP_Error( 'bucket_vault_xml', __( 'Could not parse the storage response.', 'bucket-vault' ) );
			}
			if ( isset( $xml->Contents ) ) {
				foreach ( $xml->Contents as $item ) {
					$objects[] = array(
						'key'           => (string) $item->Key,
						'size'          => (int) $item->Size,
						'last_modified' => (string) $item->LastModified,
						'etag'          => trim( (string) $item->ETag, '"' ),
					);
				}
			}
			$token = 'true' === (string) $xml->IsTruncated ? (string) $xml->NextContinuationToken : null;
		} while ( null !== $token );

		return $objects;
	}

	/**
	 * Upload a string.
	 *
	 * @param string $key         Object key.
	 * @param string $content     Body.
	 * @param string $content_type Content type.
	 * @return true|WP_Error
	 */
	public function put_object( $key, $content, $content_type = 'application/octet-stream' ) {
		$response = $this->check(
			$this->request( 'PUT', $key, array(), $content, array( 'content-type' => $content_type ) )
		);
		return is_wp_error( $response ) ? $response : true;
	}

	/**
	 * Upload a file, using multipart for large files.
	 *
	 * @param string $key  Object key.
	 * @param string $path Local file path.
	 * @return true|WP_Error
	 */
	public function upload_file( $key, $path ) {
		$size = filesize( $path );
		if ( false === $size ) {
			return new WP_Error( 'bucket_vault_file', __( 'Could not read the backup file.', 'bucket-vault' ) );
		}
		if ( $size <= self::MULTIPART_THRESHOLD ) {
			$content = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $content ) {
				return new WP_Error( 'bucket_vault_file', __( 'Could not read the backup file.', 'bucket-vault' ) );
			}
			return $this->put_object( $key, $content, 'application/zip' );
		}
		return $this->multipart_upload( $key, $path );
	}

	/**
	 * Multipart upload of a local file.
	 *
	 * @param string $key  Object key.
	 * @param string $path Local path.
	 * @return true|WP_Error
	 */
	private function multipart_upload( $key, $path ) {
		$response = $this->check( $this->request( 'POST', $key, array( 'uploads' => '' ) ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$xml = $this->parse_xml( $response['body'] );
		$upload_id = $xml ? (string) $xml->UploadId : '';
		if ( '' === $upload_id ) {
			return new WP_Error( 'bucket_vault_multipart', __( 'Storage did not return an upload id.', 'bucket-vault' ) );
		}

		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			return new WP_Error( 'bucket_vault_file', __( 'Could not open the backup file.', 'bucket-vault' ) );
		}

		$parts  = array();
		$number = 1;
		while ( ! feof( $handle ) ) {
			$chunk = fread( $handle, self::PART_SIZE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$etag = false;
			for ( $attempt = 0; $attempt < 3 && false === $etag; $attempt++ ) {
				if ( $attempt > 0 ) {
					sleep( $attempt );
				}
				$part = $this->request(
					'PUT',
					$key,
					array(
						'partNumber' => (string) $number,
						'uploadId'   => $upload_id,
					),
					$chunk
				);
				if ( ! is_wp_error( $part ) && $part['status'] >= 200 && $part['status'] < 300 ) {
					$etag = $part['headers']['etag'] ?? '';
				}
			}
			if ( false === $etag || '' === $etag ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				$this->abort_multipart( $key, $upload_id );
				return new WP_Error( 'bucket_vault_multipart', sprintf( /* translators: %d: part number */ __( 'Upload of part %d failed.', 'bucket-vault' ), $number ) );
			}
			$parts[] = array(
				'number' => $number,
				'etag'   => $etag,
			);
			++$number;
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$body = '<CompleteMultipartUpload>';
		foreach ( $parts as $part ) {
			$body .= '<Part><PartNumber>' . $part['number'] . '</PartNumber><ETag>' . htmlspecialchars( $part['etag'], ENT_XML1 ) . '</ETag></Part>';
		}
		$body .= '</CompleteMultipartUpload>';

		$response = $this->check(
			$this->request( 'POST', $key, array( 'uploadId' => $upload_id ), $body, array( 'content-type' => 'application/xml' ) )
		);
		return is_wp_error( $response ) ? $response : true;
	}

	/**
	 * Abort a multipart upload, best effort.
	 *
	 * @param string $key       Object key.
	 * @param string $upload_id Upload id.
	 */
	private function abort_multipart( $key, $upload_id ) {
		$this->request( 'DELETE', $key, array( 'uploadId' => $upload_id ) );
	}

	/**
	 * Delete an object.
	 *
	 * @param string $key Object key.
	 * @return true|WP_Error
	 */
	public function delete_object( $key ) {
		$response = $this->check( $this->request( 'DELETE', $key ) );
		return is_wp_error( $response ) ? $response : true;
	}

	/**
	 * Download an object to a local file (streamed, constant memory).
	 *
	 * @param string $key  Object key.
	 * @param string $dest Destination path.
	 * @return true|WP_Error
	 */
	public function download( $key, $dest ) {
		$url         = $this->url( $key );
		$payload     = hash( 'sha256', '' );
		$amz_date    = gmdate( 'Ymd\THis\Z' );
		$signed      = $this->signed_headers( 'GET', $url, $payload, array(), $amz_date );
		$curl_headers = $this->curl_headers( $signed, $payload, $amz_date );

		$handle = fopen( $dest, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			return new WP_Error( 'bucket_vault_file', __( 'Could not write the download file.', 'bucket-vault' ) );
		}

		$status = 0;
		$ch     = curl_init( $url );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_CUSTOMREQUEST  => 'GET',
				CURLOPT_FILE           => $handle,
				CURLOPT_HTTPHEADER     => $curl_headers,
				CURLOPT_CONNECTTIMEOUT => 15,
				CURLOPT_TIMEOUT        => 3600,
				CURLOPT_HEADERFUNCTION => function ( $curl, $line ) use ( &$status ) {
					if ( preg_match( '#^HTTP/\S+\s+(\d{3})#', $line, $m ) ) {
						$status = (int) $m[1];
					}
					return strlen( $line );
				},
			)
		);
		$ok     = curl_exec( $ch );
		$error  = curl_error( $ch );
		curl_close( $ch );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( false === $ok || $status < 200 || $status >= 300 ) {
			@unlink( $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return new WP_Error( 'bucket_vault_download', $error ? $error : sprintf( /* translators: %d: HTTP status */ __( 'Download failed (HTTP %d).', 'bucket-vault' ), $status ) );
		}
		return true;
	}

	/**
	 * Presigned GET URL.
	 *
	 * @param string $key     Object key.
	 * @param int    $expires Seconds until expiry.
	 * @return string
	 */
	public function presign_get( $key, $expires = 900 ) {
		$url      = $this->url( $key );
		$parts    = wp_parse_url( $url );
		$host     = $this->host_for( $url );
		$amz_date = gmdate( 'Ymd\THis\Z' );
		$date     = gmdate( 'Ymd' );
		$scope    = $date . '/' . $this->region . '/' . self::SERVICE . '/aws4_request';

		$query = array(
			'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
			'X-Amz-Credential'    => $this->access_key . '/' . $scope,
			'X-Amz-Date'          => $amz_date,
			'X-Amz-Expires'       => (string) $expires,
			'X-Amz-SignedHeaders' => 'host',
		);
		$canonical_query   = $this->canonical_query( $query );
		$canonical_request = "GET\n" . $parts['path'] . "\n" . $canonical_query . "\nhost:" . $host . "\n\nhost\nUNSIGNED-PAYLOAD";
		$string_to_sign    = "AWS4-HMAC-SHA256\n" . $amz_date . "\n" . $scope . "\n" . hash( 'sha256', $canonical_request );
		$signature         = hash_hmac( 'sha256', $string_to_sign, $this->signing_key( $date ) );

		return $url . '?' . $canonical_query . '&X-Amz-Signature=' . $signature;
	}

	/**
	 * Perform a signed request.
	 *
	 * @param string      $method HTTP method.
	 * @param string      $key    Object key ('' for bucket level).
	 * @param array       $query  Query params.
	 * @param string|null $body   Request body.
	 * @param array       $extra  Extra headers (signed).
	 * @return array|WP_Error [status, headers, body]
	 */
	private function request( $method, $key = '', array $query = array(), $body = null, array $extra = array() ) {
		$url      = $this->url( $key, $query );
		$payload  = hash( 'sha256', null === $body ? '' : $body );
		$amz_date = gmdate( 'Ymd\THis\Z' );
		$signed   = $this->signed_headers( $method, $url, $payload, $extra, $amz_date );
		$headers  = $this->curl_headers( $signed, $payload, $amz_date );

		$ch = curl_init( $url );
		$opts = array(
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HEADER         => true,
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_TIMEOUT        => 600,
		);
		if ( null !== $body ) {
			$opts[ CURLOPT_POSTFIELDS ] = $body;
		}
		curl_setopt_array( $ch, $opts );
		$response = curl_exec( $ch );
		if ( false === $response ) {
			$error = curl_error( $ch );
			curl_close( $ch );
			return new WP_Error( 'bucket_vault_http', $error );
		}
		$status      = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		$header_size = (int) curl_getinfo( $ch, CURLINFO_HEADER_SIZE );
		curl_close( $ch );

		return array(
			'status'  => $status,
			'headers' => $this->parse_headers( substr( $response, 0, $header_size ) ),
			'body'    => substr( $response, $header_size ),
		);
	}

	/**
	 * Signed headers for a request.
	 *
	 * @param string $method   HTTP method.
	 * @param string $url      Full URL.
	 * @param string $payload  Payload hash.
	 * @param array  $extra    Extra headers.
	 * @param string $amz_date Timestamp.
	 * @return array Lowercase header name => value (including Authorization).
	 */
	private function signed_headers( $method, $url, $payload, array $extra, $amz_date ) {
		$parts   = wp_parse_url( $url );
		$headers = array(
			'host'                 => $this->host_for( $url ),
			'x-amz-content-sha256' => $payload,
			'x-amz-date'           => $amz_date,
		);
		foreach ( $extra as $name => $value ) {
			$headers[ strtolower( $name ) ] = trim( $value );
		}
		ksort( $headers, SORT_STRING );

		$canonical_headers = '';
		foreach ( $headers as $name => $value ) {
			$canonical_headers .= $name . ':' . $value . "\n";
		}
		$signed_names = implode( ';', array_keys( $headers ) );

		$canonical_request = $method . "\n"
			. ( $parts['path'] ?? '/' ) . "\n"
			. ( $parts['query'] ?? '' ) . "\n"
			. $canonical_headers . "\n"
			. $signed_names . "\n"
			. $payload;

		$date   = substr( $amz_date, 0, 8 );
		$scope  = $date . '/' . $this->region . '/' . self::SERVICE . '/aws4_request';
		$to_sign = "AWS4-HMAC-SHA256\n" . $amz_date . "\n" . $scope . "\n" . hash( 'sha256', $canonical_request );
		$sig     = hash_hmac( 'sha256', $to_sign, $this->signing_key( $date ) );

		$headers['authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $this->access_key . '/' . $scope . ', SignedHeaders=' . $signed_names . ', Signature=' . $sig;

		return $headers;
	}

	/**
	 * Turn signed headers into cURL header lines.
	 *
	 * @param array  $signed   Signed headers.
	 * @param string $payload  Payload hash.
	 * @param string $amz_date Timestamp.
	 * @return string[]
	 */
	private function curl_headers( array $signed, $payload, $amz_date ) {
		$lines = array();
		foreach ( $signed as $name => $value ) {
			$lines[] = $name . ': ' . $value;
		}
		$lines[] = 'Expect:';
		return $lines;
	}

	/**
	 * HMAC signing key chain.
	 *
	 * @param string $date Date stamp.
	 * @return string
	 */
	private function signing_key( $date ) {
		$key = hash_hmac( 'sha256', $date, 'AWS4' . $this->secret_key, true );
		$key = hash_hmac( 'sha256', $this->region, $key, true );
		$key = hash_hmac( 'sha256', self::SERVICE, $key, true );
		return hash_hmac( 'sha256', 'aws4_request', $key, true );
	}

	/**
	 * Build the object URL (path-style).
	 *
	 * @param string $key   Object key.
	 * @param array  $query Query params.
	 * @return string
	 */
	private function url( $key = '', array $query = array() ) {
		$path = '/' . rawurlencode( $this->bucket );
		if ( '' !== $key ) {
			$path .= '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $key ) ) );
		}
		$url = $this->endpoint . $path;
		$q   = $this->canonical_query( $query );
		return '' === $q ? $url : $url . '?' . $q;
	}

	/**
	 * Canonical (sorted, RFC3986-encoded) query string.
	 *
	 * @param array $query Query params.
	 * @return string
	 */
	private function canonical_query( array $query ) {
		if ( ! $query ) {
			return '';
		}
		$pairs = array();
		foreach ( $query as $name => $value ) {
			$pairs[] = rawurlencode( (string) $name ) . '=' . rawurlencode( (string) $value );
		}
		sort( $pairs, SORT_STRING );
		return implode( '&', $pairs );
	}

	/**
	 * Host header value for a URL.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private function host_for( $url ) {
		$parts = wp_parse_url( $url );
		$host  = $parts['host'] ?? '';
		if ( ! empty( $parts['port'] ) ) {
			$host .= ':' . $parts['port'];
		}
		return $host;
	}

	/**
	 * Parse response headers (last block wins).
	 *
	 * @param string $raw Raw headers.
	 * @return array
	 */
	private function parse_headers( $raw ) {
		$headers = array();
		$blocks  = preg_split( "/\r?\n\r?\n/", trim( $raw ) );
		$last    = end( $blocks );
		foreach ( explode( "\n", (string) $last ) as $line ) {
			$line = trim( $line );
			if ( '' === $line || false === strpos( $line, ':' ) ) {
				continue;
			}
			list( $name, $value ) = explode( ':', $line, 2 );
			$headers[ strtolower( trim( $name ) ) ] = trim( $value );
		}
		return $headers;
	}

	/**
	 * Parse an XML response body.
	 *
	 * @param string $body XML.
	 * @return SimpleXMLElement|null
	 */
	private function parse_xml( $body ) {
		if ( '' === trim( (string) $body ) || ! function_exists( 'simplexml_load_string' ) ) {
			return null;
		}
		$previous = libxml_use_internal_errors( true );
		$xml      = simplexml_load_string( $body, 'SimpleXMLElement', LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return false === $xml ? null : $xml;
	}

	/**
	 * Convert a response to WP_Error on non-2xx.
	 *
	 * @param array|WP_Error $response Response.
	 * @return array|WP_Error
	 */
	private function check( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( $response['status'] >= 200 && $response['status'] < 300 ) {
			return $response;
		}
		$message = '';
		$code    = '';
		if ( preg_match( '#<Message>(.*?)</Message>#s', $response['body'], $m ) ) {
			$message = html_entity_decode( $m[1], ENT_QUOTES );
		}
		if ( preg_match( '#<Code>(.*?)</Code>#s', $response['body'], $m ) ) {
			$code = html_entity_decode( $m[1], ENT_QUOTES );
		}
		if ( '' === $message ) {
			$message = substr( wp_strip_all_tags( $response['body'] ), 0, 300 );
		}
		return new WP_Error(
			'bucket_vault_s3_error',
			sprintf(
				/* translators: 1: HTTP status, 2: error code, 3: error message */
				__( 'Storage error (HTTP %1$d %2$s): %3$s', 'bucket-vault' ),
				$response['status'],
				$code,
				'' !== $message ? $message : __( 'Request failed.', 'bucket-vault' )
			)
		);
	}
}
