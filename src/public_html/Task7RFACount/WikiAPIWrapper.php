<?php

/**
 * Wrapper for I/O. Makes it easier to test. botclasses.php getpage and edit methods can be replaced with other code when testing. For example, instead of writing to Wikipedia, I can change edit to write to a log file.
 */
class WikiAPIWrapper {
	protected $eh;
	protected $wapi;

	public function __construct( string $wiki_username, string $wiki_password, EchoHelper $eh ) {
		$this->eh = $eh;

		$this->eh->echoAndFlush( "Log in", 'api_read' );
		$this->wapi = new wikipedia();
		$this->wapi->quiet = true;
		$this->wapi->http->useragent = '[[en:User:NovemBot]], owner [[en:User:Novem Linguae]], framework [[en:User:RMCD_bot/botclasses.php]]';
		$this->wapi->login( $wiki_username, $wiki_password );
	}

	/**
	 * Builds the exception to throw when an API call fails, so that a failed call is never mistaken for a blank page or a successful edit.
	 * @param string $whatWeWereDoing For the error message. Example: "edit [[User:Amalthea/RfX/RfA count]]"
	 * @param mixed $response The decoded API response.
	 */
	private function apiFailure( string $whatWeWereDoing, $response ): Exception {
		if ( isset( $response['error'] ) ) {
			$details = ( $response['error']['code'] ?? '' ) . ': ' . ( $response['error']['info'] ?? '' );
		} else {
			$details = substr( (string)json_encode( $response ), 0, 500 );
		}
		return new Exception( "API error when trying to $whatWeWereDoing. $details" );
	}

	/**
	 * @return string|false The page's wikitext, or false if the page doesn't exist.
	 * @throws Exception If the API returns an error.
	 */
	public function getpage( string $namespace_and_title ) {
		global $SECONDS_BETWEEN_API_READS;
		$response = $this->wapi->query( '?action=query&format=json&prop=revisions&rvslots=main&rvlimit=1&rvprop=content&titles=' . urlencode( $namespace_and_title ) );
		if ( isset( $response['error'] ) || !isset( $response['query']['pages'] ) || !is_array( $response['query']['pages'] ) ) {
			throw $this->apiFailure( "read [[$namespace_and_title]]", $response );
		}
		$page = reset( $response['query']['pages'] );
		$output = $page['revisions'][0]['slots']['main']['*'] ?? false;
		$message = "Read data from page: $namespace_and_title";
		$message .= "\n\n$output";
		$this->eh->echoAndFlush( $message, 'api_read' );
		sleep( $SECONDS_BETWEEN_API_READS );
		return $output;
	}

	public function getUnreadPings() {
		$output = $this->wapi->query( '?action=query&format=json&meta=notifications&notfilter=!read' );
		$message = "Getting list of pings";
		$message .= "\n\n" . var_export( $output, true );
		$this->eh->echoAndFlush( $message, 'api_read' );
		return $output;
	}

	public function markAllPingsRead() {
		$csrfToken = $this->wapi->query( '?action=query&format=json&meta=tokens' );
		$csrfToken = $csrfToken['query']['tokens']['csrftoken'];
		$output = $this->wapi->query( "?action=echomarkread&format=json&all=1", [ 'token' => $csrfToken ] );
		$message = "Marking all pings read";
		$message .= "\n\n" . var_export( $output, true );
		$this->eh->echoAndFlush( $message, 'api_read' );
	}

	/**
	 * @todo does page title need underscores?
	 */
	public function edit( string $namespace_and_title, string $wikicode, string $editSummary ): void {
		global $READ_ONLY_TEST_MODE, $SECONDS_BETWEEN_API_EDITS;
		$message = 'Write data to page:<br /><input type="text" value="' . htmlspecialchars( $namespace_and_title ) . '" />';
		$message .= "<br />Wikitext:<br /><textarea>" . htmlspecialchars( $wikicode ) . "</textarea>";
		$message .= "<br />" . 'Edit summary:<br /><input type="text" value="' . htmlspecialchars( $editSummary ) . '" />';
		$this->eh->echoAndFlush( $message, 'api_write' );
		// echoAndFlush($READ_ONLY_TEST_MODE, 'variable');
		if ( !$READ_ONLY_TEST_MODE ) {
			$response = $this->wapi->edit(
				$namespace_and_title,
				$wikicode,
				$editSummary
			);
			if ( ( $response['edit']['result'] ?? '' ) !== 'Success' ) {
				throw $this->apiFailure( "edit [[$namespace_and_title]]", $response );
			}
			sleep( $SECONDS_BETWEEN_API_EDITS );
		}
	}

	/**
	 * @todo does page title need underscores?
	 */
	public function editSimple( string $namespace_and_title, string $wikicode, string $editSummary ): void {
		global $READ_ONLY_TEST_MODE, $SECONDS_BETWEEN_API_EDITS;
		$message = 'Write data to page:<br /><input type="text" value="' . htmlspecialchars( $namespace_and_title ) . '" />';
		$message .= "<br />Wikitext:<br /><textarea>" . htmlspecialchars( $wikicode ) . "</textarea>";
		$message .= "<br />" . 'Edit summary:<br /><input type="text" value="' . htmlspecialchars( $editSummary ) . '" />';
		$this->eh->echoAndFlush( $message, 'api_write' );
		// echoAndFlush($READ_ONLY_TEST_MODE, 'variable');
		if ( !$READ_ONLY_TEST_MODE ) {
			$response = $this->wapi->edit(
				$namespace_and_title,
				$wikicode,
				$editSummary
			);
			if ( ( $response['edit']['result'] ?? '' ) !== 'Success' ) {
				throw $this->apiFailure( "edit [[$namespace_and_title]]", $response );
			}
			sleep( $SECONDS_BETWEEN_API_EDITS );
		}
	}
}
