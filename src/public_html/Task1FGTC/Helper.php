<?php

class Helper {
	/**
	 * Grabs template Wikicode of first instance encountered of that template. Case insensitive. Returns null if no template found.
	 */
	public function sliceFirstTemplateFound( string $wikicode, string $templateName ) {
		$starting_position = strpos( strtolower( $wikicode ), "{{" . strtolower( $templateName ) );
		if ( $starting_position === false ) {
			return null;
		}
		$counter = 0;
		$length = strlen( $wikicode );
		for ( $i = $starting_position + 2; $i < $length; $i++ ) {
			$next_two = substr( $wikicode, $i, 2 );
			if ( $next_two == "{{" ) {
				$counter++;
				continue;
			} elseif ( $next_two == "}}" ) {
				if ( $counter == 0 ) {
					return substr( $wikicode, $starting_position, $i - $starting_position + 2 );
				} else {
					$counter--;
					continue;
				}
			}
		}
		return null;
	}

	/**
	 * Used by echoAndFlush()
	 */
	public function nbsp( $string ) {
		$string = preg_replace( '/\t/', '&nbsp;&nbsp;&nbsp;&nbsp;', $string );

		// replace more than 1 space in a row with &nbsp;
		$string = preg_replace( '/  /m', '&nbsp;&nbsp;', $string );
		$string = preg_replace( '/ &nbsp;/m', '&nbsp;&nbsp;', $string );
		$string = preg_replace( '/&nbsp; /m', '&nbsp;&nbsp;', $string );

		if ( $string == ' ' ) {
			$string = '&nbsp;';
		}

		return $string;
	}

	/**
	 * Similar to preg_match, except always returns the contents of the first match. No need to deal with a $matches[1] variable.
	 */
	public function preg_first_match( $regex, $haystack, $throwErrorIfNoMatch = false ) {
		preg_match( $regex, $haystack, $matches );
		if ( isset( $matches[1] ) ) {
			return $matches[1];
		}
		if ( $throwErrorIfNoMatch ) {
			throw new Exception( "RegEx match not found in the following RegEx: $regex" );
		} else {
			return '';
		}
	}

	public function deleteLastLineOfString( $string ) {
		return substr( $string, 0, strrpos( $string, "\n" ) );
	}

	public function insertStringIntoStringAtPosition( $oldstr, $str_to_insert, $pos ) {
		return substr_replace( $oldstr, $str_to_insert, $pos, 0 );
	}

	/**
	 * Escapes text so that preg_replace() inserts it as-is. In a preg_replace() replacement string, $1, $12, \\1, etc. mean "insert this matched group", so text such as "$100" or a title starting with a digit right after $1 would otherwise be mangled. Use ${1} rather than $1 next to the escaped text.
	 */
	public function escapePregReplacement( string $string ): string {
		return str_replace( [ '\\', '$' ], [ '\\\\', '\\$' ], $string );
	}

	public function insertCodeAtEndOfFirstTemplate( $wikicode, $templateNameRegExNoDelimiters, $codeToInsert ) {
		// This uses RegEx recursion (?2) to handle nested braces {{ }}.
		// https://regex101.com/r/GmiY1z/1
		return preg_replace_callback(
			'/({{' . $templateNameRegExNoDelimiters . '\s*\|?((?:(?!{{|}}).|{{(?2)}})*))(}})/is',
			static function ( $matches ) use ( $codeToInsert ) {
				// Trim whitespace before the closing }}, so that a template ending in a blank line (such as "|currentstatus = FL\n\n}}") doesn't end up with extra blank lines before the inserted code
				return rtrim( $matches[1] ) . "\n$codeToInsert\n" . $matches[3];
			},
			$wikicode,
			1
		);
	}

	public function preg_position( $regex, $haystack ) {
		preg_match( $regex, $haystack, $matches, PREG_OFFSET_CAPTURE );
		return $matches[0][1] ?? false;
	}

	public function deleteArrayValue( array $array, $valueToDelete ) {
		// delete value
		$array = array_diff( $array, [ $valueToDelete ] );
		// reindex (fix keys), 0 to whatever
		$array = array_values( $array );
		return $array;
	}

	public function deleteMiddleOfString( $string, $deleteStartPosition, $deleteEndPosition ) {
		$part1 = substr( $string, 0, $deleteStartPosition );
		$part2 = substr( $string, $deleteEndPosition );

		$final_str = $part1 . $part2;
		return $final_str;
	}

	public function deleteArrayValuesBeginningWith( array $array, string $prefix ) {
		if ( $prefix === '' ) {
			throw new InvalidArgumentException();
		}

		$array2 = [];
		foreach ( $array as $key => $value ) {
			if ( !$this->str_starts_with( $value, $prefix ) ) {
				$array2[$key] = $value;
			}
		}
		return $array2;
	}

	public function str_starts_with( $haystack, $needle ) {
		return strpos( $haystack, $needle ) === 0;
	}

	/**
	 * convert '2022-11-25T12:05:26Z' to '20221125120526', for use in Special:Contributions?offset=
	 */
	public function convertTimestampToOffsetFormat( ?string $string ): string {
		// Passing null to preg_replace. This is fine. It only happens in read only test mode, because the contribs offset is messed up.
		if ( $string === null ) {
			return '';
		}
		return preg_replace( "/[^\d]*/", '', $string );
	}
}
