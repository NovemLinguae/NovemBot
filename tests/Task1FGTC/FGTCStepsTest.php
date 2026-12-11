<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for FGTCSteps::notifyNominator(), using a mock WikiAPIWrapper so that nothing touches Wikipedia.
 */
class FGTCStepsTest extends TestCase {
	/**
	 * Builds an FGTCSteps for a topic that's partway through promotion, with the variables that notifyNominator() needs already set.
	 * @param WikiAPIWrapper $wapi
	 * @param string|null $nominator
	 */
	private function makeSteps( $wapi, $nominator ): FGTCSteps {
		$eh = $this->createStub( EchoHelper::class );
		$h = new Helper();
		$steps = new FGTCSteps( new Promote( $eh, $h ), $eh, $wapi, false, 200, 50 );
		$variables = [
			'nominator' => $nominator,
			'topicTitle' => 'North East Line stations',
			'goodOrFeatured' => 'good',
			'nominationPageTitle' => 'Wikipedia:Featured and good topic candidates/North East Line stations/archive1',
			'topicWikipediaPageTitle' => 'Wikipedia:Good topics/North East Line stations',
		];
		foreach ( $variables as $name => $value ) {
			$property = new ReflectionProperty( FGTCSteps::class, $name );
			$property->setAccessible( true );
			$property->setValue( $steps, $value );
		}
		return $steps;
	}

	private function notifyNominator( FGTCSteps $steps ): void {
		$method = new ReflectionMethod( FGTCSteps::class, 'notifyNominator' );
		$method->setAccessible( true );
		$method->invoke( $steps );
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
