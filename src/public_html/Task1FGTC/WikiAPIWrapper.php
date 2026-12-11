<?php

/** Wrapper for I/O. Makes it easier to test. botclasses.php getpage and edit methods can be replaced with other code when testing. For example, instead of writing to Wikipedia, I can change edit to write to a log file. */
class WikiAPIWrapper {
	protected $eh;
	protected $READ_ONLY_TEST_MODE;
	protected $SECONDS_BETWEEN_API_READS;
	protected $SECONDS_BETWEEN_API_EDITS;
	protected $h;
	protected $wapi;
	protected $editCount;
	protected $mostRecentRevisionTimestamp;

	public function __construct(
		string $wiki_username,
		string $wiki_password,
		EchoHelper $eh,
		bool $READ_ONLY_TEST_MODE,
		int $SECONDS_BETWEEN_API_READS,
		int $SECONDS_BETWEEN_API_EDITS,
		Helper $h
	) {
		$this->eh = $eh;
		$this->READ_ONLY_TEST_MODE = $READ_ONLY_TEST_MODE;
		$this->SECONDS_BETWEEN_API_READS = $SECONDS_BETWEEN_API_READS;
		$this->SECONDS_BETWEEN_API_EDITS = $SECONDS_BETWEEN_API_EDITS;
		$this->h = $h;

		$this->eh->echoAndFlush( "Log in", 'api_read' );
		$this->wapi = new wikipedia();
		$this->wapi->quiet = true;
		// Format per https://foundation.wikimedia.org/wiki/Policy:Wikimedia_Foundation_User-Agent_Policy : <client name>/<version> (<contact information>) <library name>. Give the contact information as (wikipedia:en; User:NovemBot), with no URL anywhere in the string. Wikimedia's CDN rate limits bots by the contact information in their user agent, and it prefers a URL over a username, but it cuts URLs off at the first colon, so https://en.wikipedia.org/wiki/User:NovemBot would share a rate limit with every bot that links to an English Wikipedia user page. See modules/profile/files/cache/contact_info.lua in operations/puppet.
		$this->wapi->http->useragent = 'NovemBot-Task1/1.0 (wikipedia:en; User:NovemBot) botclasses.php';
		$this->wapi->login( $wiki_username, $wiki_password );

		$this->editCount = 0;
		$this->mostRecentRevisionTimestamp = null;
	}

	public function setReadOnlyMode( $READ_ONLY_TEST_MODE ) {
		$this->READ_ONLY_TEST_MODE = $READ_ONLY_TEST_MODE;
	}

	/**
	 * Builds the exception to throw when an API call fails, so that a failed call is never mistaken for a blank page or a successful edit.
	 * @param string $whatWeWereDoing For the error message. Example: "edit [[Wikipedia:Goings-on]]"
	 * @param mixed $response The decoded API response.
	 */
	private function apiFailure( string $whatWeWereDoing, $response ): GiveUpOnThisTopic {
		if ( isset( $response['error'] ) ) {
			$details = ( $response['error']['code'] ?? '' ) . ': ' . ( $response['error']['info'] ?? '' );
		} else {
			$details = substr( (string)json_encode( $response ), 0, 500 );
		}
		return new GiveUpOnThisTopic( "API error when trying to $whatWeWereDoing. $details" );
	}

	/**
	 * @return string|false The page's wikitext, or false if the page doesn't exist.
	 * @throws GiveUpOnThisTopic If the API returns an error.
	 */
	public function getpage( string $namespace_and_title ) {
		$response = $this->wapi->query( '?action=query&format=json&prop=revisions&rvslots=main&rvlimit=1&rvprop=content&titles=' . urlencode( $namespace_and_title ) );
		if ( isset( $response['error'] ) || !isset( $response['query']['pages'] ) || !is_array( $response['query']['pages'] ) ) {
			throw $this->apiFailure( "read [[$namespace_and_title]]", $response );
		}
		$page = reset( $response['query']['pages'] );
		$output = $page['revisions'][0]['slots']['main']['*'] ?? false;

		$message = "Read data from page: $namespace_and_title";
		$message .= "\n\n$output";
		$this->eh->echoAndFlush( $message, 'api_read' );
		sleep( $this->SECONDS_BETWEEN_API_READS );
		return $output;
	}

	public function getUnreadPings() {
		$output = $this->wapi->query( '?action=query&format=json&meta=notifications&notfilter=!read' );
		if ( isset( $output['error'] ) || !isset( $output['query']['notifications']['list'] ) ) {
			throw $this->apiFailure( 'get the list of unread pings', $output );
		}
		$message = "Getting list of pings";
		$message .= "\n\n" . var_export( $output, true );
		$this->eh->echoAndFlush( $message, 'api_read' );
		return $output;
	}

	public function markAllPingsRead() {
		$csrfToken = $this->wapi->query( '?action=query&format=json&meta=tokens' );
		if ( !isset( $csrfToken['query']['tokens']['csrftoken'] ) ) {
			throw $this->apiFailure( 'get a CSRF token', $csrfToken );
		}
		$csrfToken = $csrfToken['query']['tokens']['csrftoken'];
		$output = $this->wapi->query( "?action=echomarkread&format=json&all=1", [ 'token' => $csrfToken ] );
		if ( !is_array( $output ) || isset( $output['error'] ) ) {
			throw $this->apiFailure( 'mark all pings read', $output );
		}
		$message = "Marking all pings read";
		$message .= "\n\n" . var_export( $output, true );
		$this->eh->echoAndFlush( $message, 'api_read' );
	}

	/**
	 * @param string $namespaceAndTitle For the error message.
	 * @param mixed $response The decoded response from botclasses edit().
	 * @throws GiveUpOnThisTopic If the edit didn't succeed.
	 */
	private function checkEditResponse( string $namespaceAndTitle, $response ): void {
		if ( ( $response['edit']['result'] ?? '' ) !== 'Success' ) {
			throw $this->apiFailure( "edit [[$namespaceAndTitle]]", $response );
		}
		// If the new wikitext is the same as the old, the edit succeeds but makes no revision, and there's no newtimestamp.
		$this->mostRecentRevisionTimestamp = $response['edit']['newtimestamp'] ?? $this->mostRecentRevisionTimestamp;
	}

	/**
	 * Make an edit, and also leave the bot's edit summary that mentions the topic and the bot task.
	 * @param string $namespaceAndTitle Title of the page to edit.
	 * @param string $wikicode
	 * @param string $topicPageTitle Title of the topic page of the topic. For wikilinking in the edit summary.
	 * @param string $goodOrFeatured For the edit summary.
	 */
	public function edit(
		string $namespaceAndTitle,
		string $wikicode,
		string $topicPageTitle,
		string $goodOrFeatured
	): void {
		$editSummary = "promote [[$topicPageTitle]] to $goodOrFeatured topic (NovemBot Task 1)";
		$message = 'Write data to page:<br /><input type="text" value="' . htmlspecialchars( $namespaceAndTitle ) . '" />';
		$message .= "<br />Wikitext:<br /><textarea>" . htmlspecialchars( $wikicode ) . "</textarea>";
		$message .= "<br />" . 'Edit summary:<br /><input type="text" value="' . htmlspecialchars( $editSummary ) . '" />';
		$this->eh->echoAndFlush( $message, 'api_write' );
		if ( !$this->READ_ONLY_TEST_MODE ) {
			$response = $this->wapi->edit(
				$namespaceAndTitle,
				$wikicode,
				$editSummary
			);
			$this->checkEditResponse( $namespaceAndTitle, $response );
			$this->editCount++;
			sleep( $this->SECONDS_BETWEEN_API_EDITS );
		}
	}

	/**
	 * Make an edit, with a custom edit summary.
	 */
	public function editSimple( string $namespaceAndTitle, string $wikicode, string $editSummary ): void {
		$message = 'Write data to page:<br /><input type="text" value="' . htmlspecialchars( $namespaceAndTitle ) . '" />';
		$message .= "<br />Wikitext:<br /><textarea>" . htmlspecialchars( $wikicode ) . "</textarea>";
		$message .= "<br />" . 'Edit summary:<br /><input type="text" value="' . htmlspecialchars( $editSummary ) . '" />';
		$this->eh->echoAndFlush( $message, 'api_write' );
		if ( !$this->READ_ONLY_TEST_MODE ) {
			$response = $this->wapi->edit(
				$namespaceAndTitle,
				$wikicode,
				$editSummary
			);
			$this->checkEditResponse( $namespaceAndTitle, $response );
			$this->editCount++;
			sleep( $this->SECONDS_BETWEEN_API_EDITS );
		}
	}

	public function purgeCache( string $namespaceAndTitle ): void {
		$message = 'Clear cache of page:<br /><input type="text" value="' . htmlspecialchars( $namespaceAndTitle ) . '" />';
		$this->eh->echoAndFlush( $message, 'message' );
		if ( !$this->READ_ONLY_TEST_MODE ) {
			$this->wapi->purgeCache( $namespaceAndTitle );
			sleep( $this->SECONDS_BETWEEN_API_EDITS );
		}
	}

	public function getRevisionIDOfMostRecentRevision( $pageTitle ) {
		$parameters = [
			"action" => "query",
			"format" => "json",
			"prop" => "revisions",
			"titles" => $pageTitle,
			"formatversion" => "2",
			"rvlimit" => "1",
			"rvdir" => "older"
		];

		$output = $this->query( $parameters );
		if ( isset( $output['error'] ) || !isset( $output['query']['pages'][0]['revisions'][0]['revid'] ) ) {
			throw $this->apiFailure( "get the latest revision ID of [[$pageTitle]]", $output );
		}
		$output = $output['query']['pages'][0]['revisions'][0]['revid'];

		$message = "Getting revision ID of latest revision";
		$message .= "\n\n" . var_export( $output, true );
		$this->eh->echoAndFlush( $message, 'api_read' );

		return $output;
	}

	public function query( array $parameters ) {
		// urlencode() everything, and start building the $_GET[] string
		array_walk( $parameters, static function ( &$value, $key ) {
			$value = $key . '=' . urlencode( $value );
		} );

		// finish building the $_GET[] string
		$string = '?' . implode( '&', $parameters );

		$output = $this->wapi->query( $string );

		return $output;
	}

	public function getEditCount() {
		return $this->editCount;
	}

	public function setEditCountToZero() {
		$this->editCount = 0;
	}

	public function getMostRecentRevisionTimestamp() {
		return $this->h->convertTimestampToOffsetFormat( $this->mostRecentRevisionTimestamp );
	}
}
