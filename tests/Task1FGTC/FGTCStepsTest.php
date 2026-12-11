<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for FGTCSteps steps, using a mock WikiAPIWrapper so that nothing touches Wikipedia.
 */
class FGTCStepsTest extends TestCase {
	/**
	 * Builds an FGTCSteps for a topic that's partway through promotion, with the variables that notifyNominator() needs already set.
	 * @param WikiAPIWrapper $wapi
	 * @param string|null $nominator
	 * @param array $moreVariables Other FGTCSteps properties to set, such as the ones a different step needs.
	 */
	private function makeSteps( $wapi, $nominator, array $moreVariables = [] ): FGTCSteps {
		$eh = $this->createStub( EchoHelper::class );
		$h = new Helper();
		$steps = new FGTCSteps( new Promote( $eh, $h ), $eh, $wapi, false, 200, 50 );
		$variables = [
			'nominator' => $nominator,
			'topicTitle' => 'North East Line stations',
			'goodOrFeatured' => 'good',
			'nominationPageTitle' => 'Wikipedia:Featured and good topic candidates/North East Line stations/archive1',
			'topicWikipediaPageTitle' => 'Wikipedia:Good topics/North East Line stations',
		] + $moreVariables;
		foreach ( $variables as $name => $value ) {
			$property = new ReflectionProperty( FGTCSteps::class, $name );
			$property->setAccessible( true );
			$property->setValue( $steps, $value );
		}
		return $steps;
	}

	private function notifyNominator( FGTCSteps $steps ): void {
		$this->runStep( $steps, 'notifyNominator' );
	}

	private function runStep( FGTCSteps $steps, string $methodName ): void {
		$method = new ReflectionMethod( FGTCSteps::class, $methodName );
		$method->setAccessible( true );
		$method->invoke( $steps );
	}

	private function getProperty( FGTCSteps $steps, string $name ) {
		$property = new ReflectionProperty( FGTCSteps::class, $name );
		$property->setAccessible( true );
		return $property->getValue( $steps );
	}

	public function test_updateTalkPagesOfArticles_recordsArticlesAlreadyInATopic() {
		$wapi = $this->createMock( WikiAPIWrapper::class );
		$wapi->method( 'getpage' )->willReturnMap( [
			[ 'Talk:MDNA (album)', "{{Article history\n|action1 = GAN\n|action1result = listed\n|currentstatus = GA\n}}" ],
			[ 'Talk:The MDNA Tour', "{{Article history\n|action1 = GAN\n|action1result = listed\n|currentstatus = GA\n|ftname = Madonna concert tours\n|ftmain = no\n}}" ],
			[ 'Talk:Gimme All Your Luvin\'', "{{Article history\n|action1 = GAN\n|action1result = listed\n|currentstatus = GA\n}}" ],
		] );
		$wapi->method( 'getRevisionIDOfMostRecentRevision' )->willReturn( 123 );
		$steps = $this->makeSteps( $wapi, null, [
			'allArticleTitles' => [ 'MDNA (album)', 'The MDNA Tour', 'Gimme All Your Luvin\'' ],
			'mainArticleTitle' => 'MDNA (album)',
			'topicTitle' => 'MDNA (album)',
			'datetime' => '06:07, 23 May 2022',
			// Left over from an earlier run of doSteps(), to check that step 4 resets it
			'articlesAlreadyInATopic' => [ 'The MDNA Tour' ],
		] );
		$this->runStep( $steps, 'updateTalkPagesOfArticles' );
		$this->assertSame( [ 'The MDNA Tour' ], $this->getProperty( $steps, 'articlesAlreadyInATopic' ) );
	}

	public function test_updateCountPage_leavesOutArticlesAlreadyInATopic() {
		$wapi = $this->createMock( WikiAPIWrapper::class );
		$wapi->method( 'getpage' )->willReturnMap( [
			[ 'Wikipedia:Good topics/count', "There are currently '''416''' good topics that encompass '''4,075''' unique articles. There are '''154''' articles in two good topics." ],
		] );
		$wapi->expects( $this->once() )
			->method( 'edit' )
			->with(
				'Wikipedia:Good topics/count',
				// 11 articles, 2 of which were already in another topic: 4,075 + 9 = 4,084, which is what a human corrected it to in https://en.wikipedia.org/w/index.php?title=Wikipedia:Good_topics/count&diff=1089335876&oldid=1089332432
				"There are currently '''417''' good topics that encompass '''4,084''' unique articles. There are '''154''' articles in two good topics."
			);
		$steps = $this->makeSteps( $wapi, null, [
			'allArticleTitles' => array_map( static fn ( $i ) => "Article $i", range( 1, 11 ) ),
			'articlesAlreadyInATopic' => [ 'Article 2', 'Article 3' ],
		] );
		$this->runStep( $steps, 'updateCountPage' );
	}

	public function test_updateCountPage_noArticlesAlreadyInATopic() {
		$wapi = $this->createMock( WikiAPIWrapper::class );
		$wapi->method( 'getpage' )->willReturn( "There are currently '''416''' good topics that encompass '''4,075''' unique articles." );
		$wapi->expects( $this->once() )
			->method( 'edit' )
			->with( 'Wikipedia:Good topics/count', "There are currently '''417''' good topics that encompass '''4,078''' unique articles." );
		$steps = $this->makeSteps( $wapi, null, [
			'allArticleTitles' => [ 'Article 1', 'Article 2', 'Article 3' ],
		] );
		$this->runStep( $steps, 'updateCountPage' );
	}

	public function test_notifyNominator_postsMessageAtBottomOfTalkPage() {
		$wapi = $this->createMock( WikiAPIWrapper::class );
		$wapi->method( 'getpage' )->willReturnMap( [
			[ 'User talk:ZKang123', "== Old section ==\nHello." ],
		] );
		$wapi->expects( $this->once() )
			->method( 'editSimple' )
			->with(
				'User talk:ZKang123',
				"== Old section ==\nHello.\n\n{{subst:FGT pass talk message|topic=North East Line stations|type=good|discussion=Wikipedia:Featured and good topic candidates/North East Line stations/archive1|user=ZKang123}}",
				$this->stringContains( '[[Wikipedia:Good topics/North East Line stations]]' )
			);
		$this->notifyNominator( $this->makeSteps( $wapi, 'ZKang123' ) );
	}

	public function test_notifyNominator_talkPageDoesNotExist() {
		$wapi = $this->createMock( WikiAPIWrapper::class );
		$wapi->method( 'getpage' )->willReturn( false );
		$wapi->expects( $this->once() )
			->method( 'editSimple' )
			->with(
				'User talk:ZKang123',
				$this->stringStartsWith( '{{subst:FGT pass talk message|' ),
				$this->anything()
			);
		$this->notifyNominator( $this->makeSteps( $wapi, 'ZKang123' ) );
	}

	public function test_notifyNominator_followsRedirect() {
		$wapi = $this->createMock( WikiAPIWrapper::class );
		$wapi->method( 'getpage' )->willReturnMap( [
			[ 'User talk:Old name', '#REDIRECT [[User talk:New name]]' ],
			[ 'User talk:New name', 'Hello.' ],
		] );
		$wapi->expects( $this->once() )
			->method( 'editSimple' )
			->with( 'User talk:New name', $this->stringStartsWith( "Hello.\n\n{{subst:FGT pass talk message|" ), $this->anything() );
		$this->notifyNominator( $this->makeSteps( $wapi, 'Old name' ) );
	}

	public function test_notifyNominator_redirectToNonTalkPage_doesNotPost() {
		$wapi = $this->createMock( WikiAPIWrapper::class );
		$wapi->method( 'getpage' )->willReturn( '#REDIRECT [[Wikipedia:Somewhere]]' );
		$wapi->expects( $this->never() )->method( 'editSimple' );
		$this->notifyNominator( $this->makeSteps( $wapi, 'Example' ) );
	}

	public function test_notifyNominator_nobots_doesNotPost() {
		$wapi = $this->createMock( WikiAPIWrapper::class );
		$wapi->method( 'getpage' )->willReturn( "{{nobots}}\nHello." );
		$wapi->expects( $this->never() )->method( 'editSimple' );
		$this->notifyNominator( $this->makeSteps( $wapi, 'Example' ) );
	}

	public function test_notifyNominator_unknownNominator_doesNotPost() {
		$wapi = $this->createMock( WikiAPIWrapper::class );
		$wapi->expects( $this->never() )->method( 'getpage' );
		$wapi->expects( $this->never() )->method( 'editSimple' );
		$this->notifyNominator( $this->makeSteps( $wapi, null ) );
	}

	public function test_notifyNominator_apiError_doesNotStopPromotion() {
		$wapi = $this->createMock( WikiAPIWrapper::class );
		$wapi->method( 'getpage' )->willThrowException( new GiveUpOnThisTopic( 'API error when trying to read [[User talk:Example]].' ) );
		$wapi->expects( $this->never() )->method( 'editSimple' );
		// Should not throw. If it did, the topic would be logged as a failed promotion even though it was promoted.
		$this->notifyNominator( $this->makeSteps( $wapi, 'Example' ) );
		$this->addToAssertionCount( 1 );
	}
}
