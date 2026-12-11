<?php

class EchoHelper {
	protected $h;

	public function __construct( Helper $h ) {
		$this->h = $h;
	}

	/**
	 * Call this before any output. Sets things up so that echoAndFlush() output shows up in the browser as it happens, instead of all at once at the end. On Toolforge this also needs `server.stream-response-body = 2` in ~/.lighttpd.conf (see src/.lighttpd.conf), otherwise lighttpd holds the whole response until PHP finishes.
	 */
	public static function setUpStreaming(): void {
		// Ask any nginx proxy in front of the tool not to buffer the response
		header( 'X-Accel-Buffering: no' );
		// Stop browsers from holding back the start of the page while they guess its content type
		header( 'X-Content-Type-Options: nosniff' );
		// Turn off PHP's own output buffering (output_buffering = 4096 in php.ini), which would hold back the first 4 KB of output
		while ( ob_get_level() > 0 ) {
			ob_end_flush();
		}
		ob_implicit_flush( true );
	}

	/** Echo to the browser instantly, without a delay. Also, convert to HTML so we don't need to use Content-Type:text/plain, which displays HTML error messages incorrectly. Also, put a border around each message. */
	public function echoAndFlush( string $str, string $type, string $variableName = '' ): void {
		global $SHORT_WIKICODE_IN_CONSOLE, $CHARACTERS_TO_ECHO, $SHOW_API_READS;

		if ( $type == 'api_read' && !$SHOW_API_READS ) {
			return;
		}

		switch ( $type ) {
			case 'api_read':
				$color = 'lightgray';
				$description = 'API read';
				$str = htmlentities( $str );
				$str = nl2br( $str );
				$str = $this->h->nbsp( $str );
				break;
			case 'api_write':
				$color = '#FFCC66';
				$description = 'API write';
				break;
			case 'variable':
				$color = 'lawngreen';
				$description = 'Variable';
				if ( $variableName ) {
					$str = $variableName . "\r\n" . $str;
				}
				$str = htmlentities( $str );
				$str = nl2br( $str );
				$str = $this->h->nbsp( $str );
				break;
			case 'error':
				$color = 'salmon';
				$description = 'Error';
				$str = htmlentities( $str );
				$str = nl2br( $str );
				$str = $this->h->nbsp( $str );
				break;
			case 'newtopic':
				$color = 'yellow';
				$description = 'Starting new topic';
				$str = htmlentities( $str );
				$str = nl2br( $str );
				$str = $this->h->nbsp( $str );
				break;
			case 'message':
				$color = 'lightblue';
				$description = "Message";
				break;
			case 'complete':
				$color = 'yellow';
				$description = 'Run complete';
				$str = htmlentities( $str );
				$str = nl2br( $str );
				$str = $this->h->nbsp( $str );
				break;
		}

		if ( $SHORT_WIKICODE_IN_CONSOLE ) {
			$str2 = substr( $str, 0, $CHARACTERS_TO_ECHO );
			if ( $str2 != $str ) {
				$str2 .= "\n\n[...]";
			}
			$str = $str2;
		}

		$str = '<div style="border: 2px solid black; margin-bottom: 1em; background-color: ' . $color . ';"><b><u>' . $description . '</u></b>:<br />' . $str . '</div>';

		echo $str;
		// ob_flush() moves output from PHP's buffer to the web server, then flush() sends it on to the browser. In the other order, each message would wait for the next one.
		if ( ob_get_level() > 0 ) {
			ob_flush();
		}
		flush();
	}

	public function html_var_export( $arr, $type, $variableName = '' ) {
		return $this->echoAndFlush( var_export( $arr, true ), $type, $variableName );
	}

	/** Don't forget to use continue; after this is called, to continue execution of the outer loop */
	public function logError( $error_message ) {
		$this->echoAndFlush( 'ERROR, SKIPPING THE REST OF THIS TOPIC: ' . $error_message, 'error' );

		// TODO: replace {{User:NovemBot/Promote}} with "Unable to promote due to $error_message. ~~~~"
	}
}
