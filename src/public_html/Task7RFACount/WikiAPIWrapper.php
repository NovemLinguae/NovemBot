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
		// Format per https://foundation.wikimedia.org/wiki/Policy:Wikimedia_Foundation_User-Agent_Policy : <client name>/<version> (<contact information>) <library name>. Give the contact information as (wikipedia:en; User:NovemBot), with no URL anywhere in the string. Wikimedia's CDN rate limits bots by the contact information in their user agent, and it prefers a URL over a username, but it cuts URLs off at the first colon, so https://en.wikipedia.org/wiki/User:NovemBot would share a rate limit with every bot that links to an English Wikipedia user page. See modules/profile/files/cache/contact_info.lua in operations/puppet.
		$this->wapi->http->useragent = 'NovemBot-Task7/1.0 (wikipedia:en; User:NovemBot) botclasses.php';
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

	/**
	 * @todo does page title need underscores?
	 */
	public function edit( string $namespace_and_title, string $wikicode, string $editSummary ): void {
		global $READ_ONLY_TEST_MODE, $SECONDS_BETWEEN_API_EDITS;
		$message = 'Write data to page:<br /><input type="text" value="' . htmlspecialchars( $namespace_and_title ) . '" />';
		$message .= "<br />Wikitext:<br /><textarea>" . htmlspecialchars( $wikicode ) . "</textarea>";
		$message .= "<br />" . 'Edit summary:<br /><input type="text" value="' . htmlspecialchars( $editSummary ) . '" />';
		$this->eh->echoAndFlush( $message, 'api_write' );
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
