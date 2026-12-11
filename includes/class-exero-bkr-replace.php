<?php
/**
 * Replaces the old addresses and folders with the new ones in the restored
 * data, without breaking PHP serialized values (their lengths are rebuilt).
 *
 * @package ExeroBKR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Value replacer.
 */
class Exero_BKR_Replace {

	/**
	 * Old => new.
	 *
	 * @var array
	 */
	private $pairs = array();

	/**
	 * Constructor.
	 *
	 * @param array $pairs Old => new.
	 */
	public function __construct( $pairs ) {
		foreach ( (array) $pairs as $old => $new ) {
			$old = (string) $old;
			if ( '' !== $old && $old !== (string) $new ) {
				$this->pairs[ $old ] = (string) $new;
			}
		}
	}

	/**
	 * Builds the pairs for a move from one site to another.
	 *
	 * @param array $from Addresses and folders of the backup (see Exero_BKR_Paths::describe()).
	 * @param array $to   The same for this site.
	 * @return array Old => new.
	 */
	public static function pairs( $from, $to ) {
		$pairs = array();
		foreach ( array( 'home', 'siteurl', 'uploads_url' ) as $key ) {
			if ( empty( $from[ $key ] ) || empty( $to[ $key ] ) ) {
				continue;
			}
			$old = untrailingslashit( $from[ $key ] );
			$new = untrailingslashit( $to[ $key ] );
			if ( $old === $new ) {
				continue;
			}
			$old_bare = preg_replace( '#^https?:#i', '', $old );
			$new_bare = preg_replace( '#^https?:#i', '', $new );
			$variants = array(
				'http:' . $old_bare  => $new,
				'https:' . $old_bare => $new,
				$old_bare            => $new_bare,
			);
			foreach ( $variants as $a => $b ) {
				$pairs[ $a ]                            = $b;
				$pairs[ str_replace( '/', '\\/', $a ) ] = str_replace( '/', '\\/', $b );
				$pairs[ rawurlencode( $a ) ]            = rawurlencode( $b );
			}
		}
		foreach ( array( 'root', 'content', 'plugins', 'themes', 'uploads' ) as $key ) {
			if ( empty( $from[ $key ] ) || empty( $to[ $key ] ) ) {
				continue;
			}
			$old = untrailingslashit( (string) $from[ $key ] );
			$new = untrailingslashit( (string) $to[ $key ] );
			if ( $old !== $new && strlen( $old ) > 3 && ! isset( $pairs[ $old ] ) ) {
				$pairs[ $old ]                            = $new;
				$pairs[ str_replace( '/', '\\/', $old ) ] = str_replace( '/', '\\/', $new );
			}
		}
		return $pairs;
	}

	/**
	 * Whether there is anything to replace.
	 *
	 * @return bool
	 */
	public function active() {
		return ! empty( $this->pairs );
	}

	/**
	 * Replaces in one database value.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public function value( $value ) {
		if ( ! $this->pairs || ! $this->contains( $value ) ) {
			return $value;
		}
		if ( is_serialized( $value ) ) {
			$result = $this->serialized( $value );
			// If the serialized value cannot be read safely, it is left as it was.
			return null === $result ? $value : $result;
		}
		return strtr( $value, $this->pairs );
	}

	/**
	 * Whether the text holds any old value.
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	private function contains( $text ) {
		foreach ( $this->pairs as $old => $new ) {
			if ( false !== strpos( $text, (string) $old ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Replaces inside a serialized value, rebuilding string lengths.
	 *
	 * @param string $data Serialized data.
	 * @return string|null Null when it cannot be parsed.
	 */
	private function serialized( $data ) {
		$data     = trim( $data );
		$position = 0;
		try {
			$out = $this->walk( $data, $position, 0 );
		} catch ( Exception $e ) {
			return null;
		}
		return strlen( $data ) === $position ? $out : null;
	}

	/**
	 * Reads one serialized token and returns it rebuilt.
	 *
	 * @param string $s     Data.
	 * @param int    $p     Position (moved forward).
	 * @param int    $depth Nesting level.
	 * @return string
	 * @throws Exception When the data is not valid.
	 */
	private function walk( $s, &$p, $depth ) {
		if ( $depth > 512 || ! isset( $s[ $p ] ) ) {
			throw new Exception( 'parse' );
		}
		$type = $s[ $p ];
		switch ( $type ) {
			case 'N':
				if ( ';' !== substr( $s, $p + 1, 1 ) ) {
					throw new Exception( 'parse' );
				}
				$p += 2;
				return 'N;';

			case 'b':
			case 'i':
			case 'd':
				$end = strpos( $s, ';', $p );
				if ( false === $end || ':' !== substr( $s, $p + 1, 1 ) ) {
					throw new Exception( 'parse' );
				}
				$token = substr( $s, $p, $end - $p + 1 );
				$p     = $end + 1;
				return $token;

			case 'r':
			case 'R':
				if ( ! preg_match( '/\G[rR]:\d+;/', $s, $m, 0, $p ) ) {
					throw new Exception( 'parse' );
				}
				$p += strlen( $m[0] );
				return $m[0];

			case 's':
				$text = $this->read_quoted( $s, $p, 's' );
				if ( ';' !== substr( $s, $p, 1 ) ) {
					throw new Exception( 'parse' );
				}
				++$p;
				$new = $this->replace_text( $text, $depth );
				return 's:' . strlen( $new ) . ':"' . $new . '";';

			case 'E':
				$start = $p;
				$this->read_quoted( $s, $p, 'E' );
				if ( ';' !== substr( $s, $p, 1 ) ) {
					throw new Exception( 'parse' );
				}
				++$p;
				return substr( $s, $start, $p - $start );

			case 'a':
				if ( ! preg_match( '/\Ga:(\d+):\{/', $s, $m, 0, $p ) ) {
					throw new Exception( 'parse' );
				}
				$p  += strlen( $m[0] );
				$out = $m[0];
				for ( $i = 0; $i < 2 * (int) $m[1]; $i++ ) {
					$out .= $this->walk( $s, $p, $depth + 1 );
				}
				return $out . $this->close( $s, $p );

			case 'O':
				$class = $this->read_quoted( $s, $p, 'O' );
				if ( ! preg_match( '/\G:(\d+):\{/', $s, $m, 0, $p ) ) {
					throw new Exception( 'parse' );
				}
				$p  += strlen( $m[0] );
				$out = 'O:' . strlen( $class ) . ':"' . $class . '"' . $m[0];
				for ( $i = 0; $i < 2 * (int) $m[1]; $i++ ) {
					$out .= $this->walk( $s, $p, $depth + 1 );
				}
				return $out . $this->close( $s, $p );

			case 'C':
				// Custom serialization: its contents belong to the class, they are copied as they are.
				$start = $p;
				$this->read_quoted( $s, $p, 'C' );
				if ( ! preg_match( '/\G:(\d+):\{/', $s, $m, 0, $p ) ) {
					throw new Exception( 'parse' );
				}
				$p += strlen( $m[0] ) + (int) $m[1];
				$this->close( $s, $p );
				return substr( $s, $start, $p - $start );
		}
		throw new Exception( 'parse' );
	}

	/**
	 * Reads X:length:"text" and returns the text.
	 *
	 * @param string $s    Data.
	 * @param int    $p    Position (moved after the closing quote).
	 * @param string $type Type letter.
	 * @return string
	 * @throws Exception When the data is not valid.
	 */
	private function read_quoted( $s, &$p, $type ) {
		if ( ! preg_match( '/\G' . $type . ':(\d+):"/', $s, $m, 0, $p ) ) {
			throw new Exception( 'parse' );
		}
		$length = (int) $m[1];
		$start  = $p + strlen( $m[0] );
		if ( '"' !== substr( $s, $start + $length, 1 ) ) {
			throw new Exception( 'parse' );
		}
		$p = $start + $length + 1;
		return (string) substr( $s, $start, $length );
	}

	/**
	 * Reads the closing brace.
	 *
	 * @param string $s Data.
	 * @param int    $p Position.
	 * @return string
	 * @throws Exception When the data is not valid.
	 */
	private function close( $s, &$p ) {
		if ( '}' !== substr( $s, $p, 1 ) ) {
			throw new Exception( 'parse' );
		}
		++$p;
		return '}';
	}

	/**
	 * Replaces inside a string, which may itself be serialized.
	 *
	 * @param string $text  Text.
	 * @param int    $depth Nesting level.
	 * @return string
	 */
	private function replace_text( $text, $depth ) {
		if ( ! $this->contains( $text ) ) {
			return $text;
		}
		if ( $depth < 8 && is_serialized( $text ) ) {
			$inner = $this->serialized( $text );
			if ( null !== $inner ) {
				return $inner;
			}
		}
		return strtr( $text, $this->pairs );
	}
}
