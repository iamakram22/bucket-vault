<?php
/**
 * Serialization-aware search & replace.
 *
 * Walks PHP-serialized data token by token, replacing inside string payloads
 * and fixing their length prefixes, so serialized options never get corrupted.
 *
 * @package BucketVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Replaces strings in plain and serialized values.
 */
final class Bucket_Vault_Search_Replace {

	private $olds  = array();
	private $news  = array();
	private $depth = 0;

	/**
	 * Constructor.
	 *
	 * @param array $pairs List of [search, replace] pairs.
	 */
	public function __construct( array $pairs ) {
		$clean = array();
		foreach ( $pairs as $pair ) {
			$old = (string) ( $pair[0] ?? '' );
			$new = (string) ( $pair[1] ?? '' );
			if ( '' === $old || $old === $new ) {
				continue;
			}
			$clean[ $old ] = $new;
		}
		uksort(
			$clean,
			function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		$this->olds = array_keys( $clean );
		$this->news = array_values( $clean );
	}

	/**
	 * Whether there is nothing to replace.
	 *
	 * @return bool
	 */
	public function is_empty() {
		return empty( $this->olds );
	}

	/**
	 * Replace in one value.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public function replace( $value ) {
		if ( ! is_string( $value ) || '' === $value || $this->is_empty() ) {
			return $value;
		}
		if ( is_serialized( $value ) ) {
			$result = $this->replace_serialized( $value );
			// If the serialized data cannot be parsed, leave it untouched rather than corrupt it.
			return null !== $result ? $result : $value;
		}
		return str_replace( $this->olds, $this->news, $value );
	}

	/**
	 * Replace inside a serialized string.
	 *
	 * @param string $value Serialized value.
	 * @return string|null
	 */
	private function replace_serialized( $value ) {
		$pos = 0;
		$out = $this->parse( $value, $pos );
		return ( null !== $out && $pos === strlen( $value ) ) ? $out : null;
	}

	/**
	 * Parse and rebuild one serialized token.
	 *
	 * @param string $s Serialized data.
	 * @param int    $i Cursor (by reference).
	 * @return string|null
	 */
	private function parse( $s, &$i ) {
		$len = strlen( $s );
		if ( $i >= $len ) {
			return null;
		}
		$type = $s[ $i ];

		if ( 'N' === $type ) {
			if ( 'N;' !== substr( $s, $i, 2 ) ) {
				return null;
			}
			$i += 2;
			return 'N;';
		}

		if ( 'b' === $type || 'i' === $type || 'd' === $type || 'r' === $type || 'R' === $type ) {
			$end = strpos( $s, ';', $i );
			if ( false === $end ) {
				return null;
			}
			$token = substr( $s, $i, $end - $i + 1 );
			$i     = $end + 1;
			return $token;
		}

		if ( 's' === $type || 'E' === $type ) {
			if ( ( $s[ $i + 1 ] ?? '' ) !== ':' ) {
				return null;
			}
			$j   = $i + 2;
			$num = '';
			while ( $j < $len && ctype_digit( $s[ $j ] ) ) {
				$num .= $s[ $j ];
				++$j;
			}
			if ( '' === $num || ( $s[ $j ] ?? '' ) !== ':' || ( $s[ $j + 1 ] ?? '' ) !== '"' ) {
				return null;
			}
			$n     = (int) $num;
			$start = $j + 2;
			if ( $start + $n + 2 > $len ) {
				return null;
			}
			$content = substr( $s, $start, $n );
			if ( '";' !== substr( $s, $start + $n, 2 ) ) {
				return null;
			}
			$i = $start + $n + 2;

			if ( 'E' === $type ) {
				return 'E:' . $n . ':"' . $content . '";';
			}

			$new = str_replace( $this->olds, $this->news, $content );
			if ( $this->depth < 10 && is_serialized( $new ) ) {
				++$this->depth;
				$inner = $this->replace_serialized( $new );
				--$this->depth;
				if ( null !== $inner ) {
					$new = $inner;
				}
			}
			return 's:' . strlen( $new ) . ':"' . $new . '";';
		}

		if ( 'a' === $type ) {
			if ( ( $s[ $i + 1 ] ?? '' ) !== ':' ) {
				return null;
			}
			$j   = $i + 2;
			$num = '';
			while ( $j < $len && ctype_digit( $s[ $j ] ) ) {
				$num .= $s[ $j ];
				++$j;
			}
			if ( '' === $num || ( $s[ $j ] ?? '' ) !== ':' || ( $s[ $j + 1 ] ?? '' ) !== '{' ) {
				return null;
			}
			$i   = $j + 2;
			$out = 'a:' . $num . ':{';
			for ( $k = 0; $k < ( (int) $num ) * 2; $k++ ) {
				$token = $this->parse( $s, $i );
				if ( null === $token ) {
					return null;
				}
				$out .= $token;
			}
			if ( ( $s[ $i ] ?? '' ) !== '}' ) {
				return null;
			}
			++$i;
			return $out . '}';
		}

		if ( 'O' === $type ) {
			if ( ( $s[ $i + 1 ] ?? '' ) !== ':' ) {
				return null;
			}
			$j   = $i + 2;
			$num = '';
			while ( $j < $len && ctype_digit( $s[ $j ] ) ) {
				$num .= $s[ $j ];
				++$j;
			}
			if ( '' === $num || ( $s[ $j ] ?? '' ) !== ':' || ( $s[ $j + 1 ] ?? '' ) !== '"' ) {
				return null;
			}
			$class_len   = (int) $num;
			$class_start = $j + 2;
			if ( $class_start + $class_len + 2 > $len ) {
				return null;
			}
			$class = substr( $s, $class_start, $class_len );
			if ( '":' !== substr( $s, $class_start + $class_len, 2 ) ) {
				return null;
			}
			$j     = $class_start + $class_len + 2;
			$count = '';
			while ( $j < $len && ctype_digit( $s[ $j ] ) ) {
				$count .= $s[ $j ];
				++$j;
			}
			if ( '' === $count || ( $s[ $j ] ?? '' ) !== ':' || ( $s[ $j + 1 ] ?? '' ) !== '{' ) {
				return null;
			}
			$i   = $j + 2;
			$out = 'O:' . $class_len . ':"' . $class . '":' . $count . ':{';
			for ( $k = 0; $k < ( (int) $count ) * 2; $k++ ) {
				$token = $this->parse( $s, $i );
				if ( null === $token ) {
					return null;
				}
				$out .= $token;
			}
			if ( ( $s[ $i ] ?? '' ) !== '}' ) {
				return null;
			}
			++$i;
			return $out . '}';
		}

		if ( 'C' === $type ) {
			// Custom object: copy unchanged.
			if ( ( $s[ $i + 1 ] ?? '' ) !== ':' ) {
				return null;
			}
			$j   = $i + 2;
			$num = '';
			while ( $j < $len && ctype_digit( $s[ $j ] ) ) {
				$num .= $s[ $j ];
				++$j;
			}
			if ( '' === $num || ( $s[ $j ] ?? '' ) !== ':' || ( $s[ $j + 1 ] ?? '' ) !== '"' ) {
				return null;
			}
			$class_len   = (int) $num;
			$class_start = $j + 2;
			if ( $class_start + $class_len + 2 > $len ) {
				return null;
			}
			if ( '":' !== substr( $s, $class_start + $class_len, 2 ) ) {
				return null;
			}
			$j    = $class_start + $class_len + 2;
			$plen = '';
			while ( $j < $len && ctype_digit( $s[ $j ] ) ) {
				$plen .= $s[ $j ];
				++$j;
			}
			if ( '' === $plen || ( $s[ $j ] ?? '' ) !== ':' || ( $s[ $j + 1 ] ?? '' ) !== '{' ) {
				return null;
			}
			$payload_start = $j + 2;
			$payload_len   = (int) $plen;
			if ( $payload_start + $payload_len + 1 > $len ) {
				return null;
			}
			if ( '}' !== ( $s[ $payload_start + $payload_len ] ?? '' ) ) {
				return null;
			}
			$token = substr( $s, $i, $payload_start + $payload_len + 1 - $i );
			$i     = $payload_start + $payload_len + 1;
			return $token;
		}

		return null;
	}
}
