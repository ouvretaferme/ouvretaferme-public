<?php
namespace dev;

require_once __DIR__.'/NotifiableFixture.php';

/**
 * À quels observateurs va un événement et ce que l'émetteur en reçoit (`Notifiable::notify()`), puis ce que doit rendre
 * le seul répondant d'un service facultatif : toutes les opérations demandées et aucune autre, chacune en closure
 * (`notifyService()`), ou une classe fille du contrat (`notifyProvider()`).
 *
 * Les refus se jouent sur `\Package::checkService()` et `\Package::checkProvider()`, avec des déclarations construites
 * ici. Qu'une façade trouve son répondant s'éprouve ailleurs. Avec `notifyService()`, le cas est dans un test du
 * package qui répond ; avec `notifyProvider()`, dans un test du package qui demande.
 *
 * Lancement : dev/test package=dev file=Notifiable
 */
class NotifiableTest extends \Test {

	private array $observersInitial = [];

	public function setUp(): void {

		$this->observersInitial = \Package::getObservers();

		$observers = $this->observersInitial;

		$observers['lib']['notifiableEmitter'] = [
			'getNames' => ['notifiableObserver'],
			'fillValues' => ['notifiableObserver'],
			'getStop' => ['notifiableObserver', 'notifiableObserver'],
			'getReader' => ['notifiableObserver'],
			'getCard' => ['notifiableObserver'],
		];
		$observers['lib']['notifiableOther'] = [
			'getNames' => ['notifiableObserver'],
			'getReader' => ['notifiableObserver'],
			'getCard' => ['notifiableObserver'],
		];
		$observers['lib']['lime']['getNames'] = ['notifiableObserver'];
		$observers['ui']['notifiableEmitter'] = ['getNames' => ['notifiableObserver']];

		\Package::setObservers($observers);

	}

	public function tearDown(): void {
		\Package::setObservers($this->observersInitial);
	}

	public function testTheEmitterGivesTheObserverAndThePackage(): void {

		$this->assertEquals([['lib', 1, 2]], \notifiableEmitter\EmitterLib::emit('getNames', 1, 2), 'l\'observateur Lib, avec les arguments de l\'événement');
		$this->assertEquals([['ui', 1]], \notifiableEmitter\EmitterUi::emit('getNames', 1), 'l\'observateur Ui pour une classe en Ui');
		$this->assertEquals([['ui', 2]], \NotifiableTemplate::emit('notifiableEmitter\\getNames', 2), 'l\'observateur Ui pour un gabarit');
		$this->assertEquals([['lime']], \NotifiableEmitter::emit('getNames'), 'une classe sans espace de noms émet sous lime');
		$this->assertEquals([['lib', 3]], \notifiableObserver\EmitterChildLib::emit('getNames', 3), 'une classe fille émet sous le package de la classe dont elle hérite l\'appel');

	}

	public function testAnEventWithItsPackageIsReadAsIs(): void {

		$this->assertEquals([['other', 4]], \notifiableEmitter\EmitterLib::emit('notifiableOther\\getNames', 4), 'le package de l\'événement passe devant celui de la classe');
		$this->assertEquals([['other', 5]], \NotifiableEmitter::emit('notifiableOther\\getNames', 5), 'et devant lime');

	}

	public function testAnEventWithoutObserver(): void {

		$this->assertEquals([], \notifiableEmitter\EmitterLib::emit('getNothing'), 'un événement que personne n\'écoute');
		$this->assertEquals([], \notifiableEmitter\EmitterLib::emit('notifiableAbsent\\getNames'), 'un package que personne n\'écoute');

		$this->assertEquals([], \notifiableEmitter\EmitterLib::getService('getNothing'), 'aucun service');
		$this->assertEquals([], \notifiableEmitter\EmitterLib::getProvider('getNothing'), 'aucun prestataire');

	}

	public function testAnObserverOutputStopsTheNextObservers(): void {

		\notifiableObserver\NotifiableEmitterObserverLib::$stops = 0;

		$this->assertEquals(['stop'], \notifiableEmitter\EmitterLib::emit('getStop'), 'la sortie de l\'observateur est rendue telle quelle');
		$this->assertEquals(1, \notifiableObserver\NotifiableEmitterObserverLib::$stops, 'le second observateur n\'est pas appelé');

	}

	public function testAnObserverWritesInItsArgument(): void {

		$this->assertEquals(['lib'], \notifiableEmitter\EmitterLib::collect('fillValues'), 'l\'émetteur relit la liste que l\'observateur a remplie');

	}

	public function testTheServiceOfTheOnlyAnswer(): void {

		$service = $this->getService();

		$this->assertEquals([], \Package::checkService('notifiableEmitter\\getReader', ['read', 'write'], []), 'aucun répondant');
		$this->assertEquals($service, \Package::checkService('notifiableEmitter\\getReader', ['read', 'write'], [$service]), 'le service, tel que déclaré');

		$this->assertEquals(['read', 'write'], array_keys(\notifiableEmitter\EmitterLib::getService('getReader')), 'le service du répondant à l\'événement');

	}

	public function testAServiceIsRefused(): void {

		$service = $this->getService();

		$refusals = [
			'Only one package can answer \'notifiableEmitter\\getReader\', 2 do' => [$service, $service],
			'Operation \'erase\' of \'notifiableEmitter\\getReader\' is unknown' => [$service + ['erase' => fn() => NULL]],
			'Operation \'read\' of \'notifiableEmitter\\getReader\' is not a closure' => [['read' => 'intval'] + $service],
			'Operation \'write\' of \'notifiableEmitter\\getReader\' is missing' => [array_diff_key($service, ['write' => TRUE])],
		];

		foreach($refusals as $message => $declarations) {
			$this->assertRefused($message, fn() => \Package::checkService('notifiableEmitter\\getReader', ['read', 'write'], $declarations));
		}

	}

	public function testTheProviderOfTheOnlyAnswer(): void {

		$this->assertEquals([], \Package::checkProvider('notifiableEmitter\\getCard', \notifiableEmitter\CardProviderLib::class, []), 'aucun répondant');
		$this->assertEquals([\notifiableObserver\CardLib::class], \Package::checkProvider('notifiableEmitter\\getCard', \notifiableEmitter\CardProviderLib::class, [\notifiableObserver\CardLib::class]), 'la classe déclarée');

		$this->assertEquals([\notifiableObserver\CardLib::class], \notifiableEmitter\EmitterLib::getProvider('getCard'), 'la classe du répondant à l\'événement');

	}

	public function testAProviderIsRefused(): void {

		$refusals = [
			'Only one package can answer \'notifiableEmitter\\getCard\', 2 do' => [\notifiableObserver\CardLib::class, \notifiableObserver\CardLib::class],
			'Class \'notifiableEmitter\\EmitterLib\' of \'notifiableEmitter\\getCard\' does not extend \'notifiableEmitter\\CardProviderLib\'' => [\notifiableEmitter\EmitterLib::class],
			'Class \'notifiableEmitter\\CardProviderLib\' of \'notifiableEmitter\\getCard\' does not extend \'notifiableEmitter\\CardProviderLib\'' => [\notifiableEmitter\CardProviderLib::class],
		];

		foreach($refusals as $message => $declarations) {
			$this->assertRefused($message, fn() => \Package::checkProvider('notifiableEmitter\\getCard', \notifiableEmitter\CardProviderLib::class, $declarations));
		}

	}

	public function testARefusalNamesTheWholeEvent(): void {

		$observers = \Package::getObservers();

		foreach(['notifiableEmitter', 'notifiableOther'] as $package) {
			$observers['lib'][$package]['getReader'][] = 'notifiableObserver';
			$observers['lib'][$package]['getCard'][] = 'notifiableObserver';
		}

		\Package::setObservers($observers);

		$this->assertRefused('Only one package can answer \'notifiableEmitter\\getReader\', 2 do', fn() => \notifiableEmitter\EmitterLib::getService('getReader'));
		$this->assertRefused('Only one package can answer \'notifiableOther\\getReader\', 2 do', fn() => \notifiableEmitter\EmitterLib::getService('notifiableOther\\getReader'));
		$this->assertRefused('Only one package can answer \'notifiableEmitter\\getCard\', 2 do', fn() => \notifiableEmitter\EmitterLib::getProvider('getCard'));
		$this->assertRefused('Only one package can answer \'notifiableOther\\getCard\', 2 do', fn() => \notifiableEmitter\EmitterLib::getProvider('notifiableOther\\getCard'));

	}

	/** @return array<string, \Closure> */
	private function getService(): array {
		return ['read' => fn() => 'read', 'write' => fn() => 'write'];
	}

	private function assertRefused(string $message, \Closure $ask): void {

		try {
			$ask();
			$this->assertFail('accepté au lieu de refuser par « '.$message.' »');
		} catch(\Exception $exception) {
			$this->assertEquals($message, $exception->getMessage());
		}

	}

}
?>
