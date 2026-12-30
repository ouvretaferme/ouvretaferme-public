<?php
namespace amap;

/**
 * Le nom des adhérents dans l'inscription que le producteur ouvre depuis son contrat.
 *
 * Ce qui s'y prouve :
 * 1. la liste « Adhérent » du producteur nomme celle qu'il a déjà pour cliente comme sa fiche client, et garde le
 *    nom de l'AMAP à qui n'a jamais souscrit chez lui ;
 * 2. elle se range par le nom qu'elle montre, et une longue liste s'arrête dans cet ordre, à vingt noms ;
 * 3. sa cliente s'y trouve en tapant l'un ou l'autre de ses deux noms, sans tenir compte des accents ;
 * 4. un client d'un autre producteur n'y prend pas le nom que cet autre lui donne ;
 * 5. la liste du bureau garde les noms de l'AMAP, comme celle d'un adhérent qui se dirait producteur ;
 * 6. le champ prérempli, la relecture et « Je signe pour … » portent le nom de la liste, le second adhérent
 *    gardant celui de l'AMAP.
 *
 * Décor : `SubscriptionFixtureTest`, deux adhérentes qui ont souscrit et que le producteur a renommées chez lui.
 *
 * Lancement : dev/test package=amap file=SubscriptionEnrollNamed
 */
class SubscriptionEnrollNamedTest extends SubscriptionFixtureTest {

	public function testTheProducerReadsHisOwnNames(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, , , , $eCustomerFirst, $eCustomerLast, $eCustomerNew] = $this->namedScene();

		$names = $this->proposed($eContract, 'zzTest', 'contract');

		$this->assertEquals('Marthe ZZALPHÉE', $names[$eCustomerFirst['id']] ?? NULL, 'la cliente ne porte pas le nom de sa fiche chez le producteur');
		$this->assertEquals($eCustomerNew->getName(), $names[$eCustomerNew['id']] ?? NULL, 'qui n\'a jamais souscrit chez lui perd le nom de l\'AMAP');

		$ids = array_keys($names);
		$this->assertTrue(array_search($eCustomerFirst['id'], $ids) < array_search($eCustomerNew['id'], $ids), 'la liste ne se range pas par le nom affiché, une cliente en A après l\'adhérent en T');
		$this->assertTrue(array_search($eCustomerNew['id'], $ids) < array_search($eCustomerLast['id'], $ids), 'la liste ne se range pas par le nom affiché, une cliente en Z avant l\'adhérent en T');

		$this->assertEquals([$eCustomerFirst['id'] => 'Marthe ZZALPHÉE'], $this->proposed($eContract, 'zzalphee', 'contract'), 'le nom que la liste montre ne trouve pas la cliente');
		$this->assertEquals([$eCustomerFirst['id'], $eCustomerNew['id']], array_keys($this->proposed($eContract, 'marthe', 'contract')), 'la cliente et l\'adhérent de même prénom, l\'un sous chaque nom, ne sortent pas ensemble');
		$this->assertEquals('Marthe ZZALPHÉE', $this->proposed($eContract, 'Solange', 'contract')[$eCustomerFirst['id']] ?? NULL, 'le nom de l\'AMAP ne trouve plus la cliente');

	}

	public function testALongListStopsInTheOrderItShows(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		self::lockDecor();

		[$eStructureAmap, $eContract, , , , $eCustomerFirst, $eCustomerLast] = $this->namedScene();

		$this->connect(self::USER);

		// Tous avant Solange, que le producteur nomme ZZALPHÉE : par les noms de l'AMAP, elle est la vingt et unième
		for($i = 10; $i < 30; $i++) {
			$this->customer($eStructureAmap, 'Aaron '.$i);
		}

		$this->connect($this->userProducer);

		$names = $this->proposed($eContract, 'zz', 'contract');

		$this->assertEquals(20, count($names), 'la liste ne s\'arrête plus à vingt noms');
		$this->assertEquals($eCustomerFirst['id'], array_key_first($names), 'la liste coupe par les noms de l\'AMAP : la première qu\'elle devait montrer manque');
		$this->assertFalse(isset($names[$eCustomerLast['id']]), 'la liste va jusqu\'à la dernière cliente et parait complète');

	}

	public function testAnotherProducerNamesNobodyHere(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, , , , $eCustomerFirst] = $this->namedScene();

		// Sans `build()` : la souscription change de producteur, ce que le produit ne fait jamais, pour ne plus en laisser qu'ailleurs.
		$eProducerOther = $this->link($this->structureSecond);
		Contract::model()->update($eContract, ['producer' => $eProducerOther]);

		$this->assertTrue(SubscriptionLib::getNamedByProducer($eProducerOther)->offsetExists($eCustomerFirst['id']), 'témoin : l\'autre producteur n\'a pas la cliente');
		$this->assertTrue(SubscriptionLib::getNamedByProducer($eContract['producer'])->empty(), 'le producteur nomme les clients d\'un autre');

	}

	public function testTheOfficeAndTheMembersReadTheNamesOfTheAmap(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, , , , $eCustomerFirst] = $this->namedScene();

		$this->connect(self::USER);

		foreach(['collective', 'customer', ''] as $origin) {
			$this->assertEquals($eCustomerFirst->getName(), $this->proposed($eContract, 'Solange', $origin)[$eCustomerFirst['id']] ?? NULL, 'le bureau lit le nom du producteur, origine « '.$origin.' »');
		}

		$eUser = $this->getUser($this->userEmployee);
		$this->customer($eStructureAmap, 'Nour', $eUser, $eUser['email']);
		$this->connect($this->userEmployee);

		$this->assertFalse($eContract['producer']['producer']->canSelling(), 'témoin : l\'adhérent vend chez le producteur');
		$this->assertEquals($eCustomerFirst->getName(), $this->proposed($eContract, 'Solange', 'contract')[$eCustomerFirst['id']] ?? NULL, 'un adhérent lit le nom que le producteur donne à sa cliente');
		$this->assertEquals([], $this->proposed($eContract, 'zzalphee', 'contract'), 'un adhérent cherche parmi les clients du producteur');

	}

	public function testTheFormKeepsTheNameOfTheList(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eProduct, $ePoint, $cDistribution, $eCustomerFirst, $eCustomerLast] = $this->namedScene();

		$html = $this->renderRoute($this->urlEnroll($eContract).'?customer='.$eCustomerFirst['id']);

		$this->assertEquals([TRUE, FALSE], [str_contains($html, 'Marthe ZZALPHÉE'), str_contains($html, 'Solange')], 'le champ prérempli ne porte pas le nom de la liste');
		$this->assertTrue(str_contains($this->flatten($html), 'Je signe pour Marthe ZZALPHÉE'), 'la signature ne porte pas le nom de la liste');

		$input = ['customerSecond' => $eCustomerLast['id'], 'origin' => 'contract'] + $this->post($eContract, $eCustomerFirst, $eProduct, $ePoint, $cDistribution->getIds());

		$this->assertEquals(['Marthe ZZALPHÉE', $eCustomerLast->getName()], $this->reviewed($input), 'la relecture du producteur ne nomme pas les deux adhérentes comme ses souscriptions');
		$this->assertEquals([$eCustomerFirst->getName(), $eCustomerLast->getName()], $this->reviewed(['origin' => 'collective'] + $input), 'la relecture du bureau ne garde pas les noms de l\'AMAP');

	}

	/**
	 * Deux adhérentes ont souscrit et portent un autre nom chez le producteur, l'une rangée avant tous les autres et
	 * l'autre après ; un troisième adhérent, du même prénom que la première chez le producteur, n'a rien souscrit.
	 */
	private function namedScene(): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eCustomerFirst = $this->customer($eStructureAmap, 'Solange');
		$eCustomerLast = $this->customer($eStructureAmap, 'Aline');
		$eCustomerNew = $this->customer($eStructureAmap, 'Marthe');

		$this->rename($this->engage($eStructureAmap, $eContract, $eCustomerFirst, $eProduct, $ePoint, $cDistribution), 'Marthe', 'ZZALPHÉE');
		$this->rename($this->engage($eStructureAmap, $eContract, $eCustomerLast, $eProduct, $ePoint, $cDistribution), 'Berthe', 'ZZZULU');

		$this->connect($this->userProducer);

		return [$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution, $eCustomerFirst, $eCustomerLast, $eCustomerNew];

	}

	/** Sans `build()` : le nom qu'un producteur donne à sa cliente ne dépend pas de l'AMAP, et ce test le veut autre. */
	private function rename(Subscription $eSubscription, string $firstName, string $lastName): void {

		$eSubscriptionRead = SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection());

		$this->inStructure($this->getStructure($this->structureFirst), function() use ($eSubscriptionRead, $firstName, $lastName) {
			\selling\Customer::model()
				->whereId($eSubscriptionRead['customerProducer'])
				->update(['firstName' => $firstName, 'lastName' => $lastName, 'name' => $firstName.' '.$lastName]);
		});

	}

	/** Les noms que la liste propose, dans son ordre, par la fiche de l'AMAP. */
	private function proposed(Contract $eContract, string $query, string $origin): array {

		$action = $this->executePageAction('amap/subscription:query', ['contract' => $eContract['id'], 'query' => $query, 'origin' => $origin]);

		$names = [];

		foreach(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->cCustomer as $eCustomer) {
			$names[$eCustomer['id']] = $eCustomer->getName();
		}

		return $names;

	}

	/** Les deux noms de la relecture que refait un geste du formulaire. */
	private function reviewed(array $input): array {

		$eSubscription = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($this->executePageAction('amap/subscription:plannedEnroll', $input))->eSubscription;

		return [$eSubscription['customer']->getName(), $eSubscription['customerSecond']->getName()];

	}

	private function urlEnroll(Contract $eContract): string {
		return 'ferme/'.$this->structureFirst.'/amap/'.$eContract['producer']['id'].'/contrats/'.$eContract['id'].'/inscrire';
	}

}
