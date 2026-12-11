<?php

class View {
	/**
	 * flushing (ob_flush, flush) doesn't appear to work on Toolforge web due to gzip compression. Works in CLI though. Deleting all the flushing code for now and just using echo.
	 *
	 * TODO: try sending `X-Accel-Buffering: no` via PHP's header() function, which asks the proxy not to buffer the response
	 */
	public static function print( $str ) {
		echo $str;
	}

	public static function setHeaders() {
		header( 'Content-Type: text/plain; charset=utf-8' );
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
