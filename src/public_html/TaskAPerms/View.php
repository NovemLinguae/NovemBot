<?php

class View {
	/**
	 * Echo, then flush, so that each line shows up in the browser as it happens instead of all at once at the end. On Toolforge this also needs `server.stream-response-body = 2` in ~/.lighttpd.conf (see src/.lighttpd.conf), otherwise lighttpd holds the whole response until PHP finishes.
	 */
	public static function print( $str ) {
		echo $str;
		flush();
	}

	public static function setHeaders() {
		header( 'Content-Type: text/plain; charset=utf-8' );
		// Ask any nginx proxy in front of the tool not to buffer the response
		header( 'X-Accel-Buffering: no' );
		// Stop browsers from holding back the start of a text/plain page while they guess its content type
		header( 'X-Content-Type-Options: nosniff' );
		// Turn off PHP's own output buffering (output_buffering = 4096 in php.ini), which would hold back the first 4 KB of output
		while ( ob_get_level() > 0 ) {
			ob_end_flush();
		}
		ob_implicit_flush( true );
	}

	public static function dieIfInvalidPassword( $correctPassword ) {
		// Keep randos from running the bot in browser and in bash. Use !== so that number-like strings such as "1e3" and "1000" don't count as equal, and refuse to run if the password in config.php is blank, so that a blank password can't get in.
		$isPasswordBlankInConfig = !is_string( $correctPassword ) || $correctPassword === '';
		$hasWrongWebPassword = ( $_GET['password'] ?? '' ) !== $correctPassword;
		$hasWrongBashPassword = ( $_SERVER['argv'][1] ?? '' ) !== $correctPassword;
		$hasNoCorrectPasswords = $hasWrongWebPassword && $hasWrongBashPassword;
		if ( $isPasswordBlankInConfig || $hasNoCorrectPasswords ) {
			die( 'Invalid password.' );
		}
	}
}
