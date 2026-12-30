<?php
namespace amap;

/**
 * Quatre gestes sur une souscription qui jugent leur garde sur l'état validé pendant qu'ils s'écrivent,
 * et non sur ce qu'ils avaient lu avant leur transaction :
 * 1. la résiliation juge R12 (`SaleLib::getBlocking()`) derrière le verrou de l'AMAP, et non avant :
 *    une vente que le producteur règle ou livre pendant l'attente refuse la résiliation au lieu d'être
 *    vidée ;
 * 2. l'inscription d'un foyer sans fiche chez le producteur tient sa fiche du collectif avant de
 *    chercher de nouveau celle du producteur : deux inscriptions simultanées n'en créent pas deux ;
 * 3. la suppression d'un brouillon relit son statut sous verrou : signé entre la lecture de la page et
 *    l'écriture, il n'est pas supprimé ;
 * 4. la signature relit sa formule sous le verrou du contrat : retirée pendant l'attente, elle refuse
 *    l'engagement au lieu de l'écrire.
 *
 * Les courses jouent sur le décor semé hors transaction (`seedRace()`) : un processus à part tient le
 * verrou, ou une seconde connexion valide l'écriture concurrente pendant que l'instantané de la
 * méthode est ouvert.
 *
 * Décor : `SubscriptionFixtureTest`, ses courses, et ce que ce test sème pour lui hors transaction
 * (`seedLock()`). La seconde connexion n'écrit que sur ce qu'il a semé.
 *
 * Lancement : dev/test package=amap file=SubscriptionLock
 */
class SubscriptionLockTest extends SubscriptionFixtureTest {

	const FIRST_NAME_LOCK = 'Verrou';
	const FIRST_NAME_DRAFT = 'Verrou brouillon';
	const NAME_FORMULA = 'zzTest verrou formule';

	private int $raceCustomer = 0;

	/** Le brouillon du test a été signé par la seconde connexion, et `tearDown()` le rétablit. */
	private bool $signedConcurrently = FALSE;

	/** Le brouillon et la formule que ce test sème pour lui sur le contrat des courses. */
	private int $lockDraft = 0;
	private int $lockContractProduct = 0;

	private ?string $lockFailure = NULL;

	public function init(): void {

		parent::init();

		$this->seedRace();

		if($this->assertRace()) {

			$eUserOnline = \user\ConnectionLib::getOnline();

			try {
				\structure\StructureLib::keepConnection(fn() => $this->seedLock());
			} catch(\Throwable $e) {
				$this->lockFailure = $e->getMessage().' ('.$e->getFile().':'.$e->getLine().')';
			}

			\user\ConnectionLib::setOnline($eUserOnline);

		}

	}

	/**
	 * Ce que ce test écrit hors de toute transaction, retrouvé ou créé à chaque passe, pour que la
	 * seconde connexion n'écrive que sur ce qui lui appartient :
	 * - l'adhérent sans compte ni adresse du collectif des courses, dont le processus à part ne
	 *   verrouille qu'une ligne validée ;
	 * - un brouillon d'un second adhérent, que la seconde connexion signe puis que `tearDown()` remet
	 *   en brouillon ;
	 * - une seconde formule du contrat des courses, que la seconde connexion retire et que la passe
	 *   suivante repose.
	 */
	private function seedLock(): void {

		$eStructureAmap = $this->getStructure($this->raceAmap);

		$this->connect(\user\UserLib::getByEmail(self::EMAIL_RACE, ['id'])['id']);

		$this->raceCustomer = $this->seedCustomer($eStructureAmap, self::FIRST_NAME_LOCK)['id'];

		$eContract = ContractLib::getById($this->raceContract, Contract::getSelection());
		$eStructureProducer = $this->producer($eContract)['producer'];

		$eProduct = \product\Product::model()
			->select(['id', 'privatePrice'])
			->whereStructure($eStructureProducer)
			->whereName(self::NAME_FORMULA)
			->get();

		$eCatalog = ContractProductLib::getByContract($eContract)->first()['catalog'];

		if($eProduct->empty()) {

			$eProduct = $this->product(4.5, $eStructureProducer);

			// Le nom se pose après la création, que le décor commun nomme au hasard : c'est par lui que
			// la passe suivante retrouve le produit. `build()` n'a rien à juger d'un nom de décor.
			\product\Product::model()->update($eProduct, ['name' => self::NAME_FORMULA]);

			$this->offer($eCatalog, $eProduct, $eStructureProducer);

		}

		$eContractProduct = ContractProduct::model()
			->select('id')
			->whereContract($eContract)
			->whereProduct($eProduct)
			->get();

		if($eContractProduct->empty()) {
			$eContractProduct = $this->line($eContract, $eProduct, $eCatalog);
		}

		$this->lockContractProduct = $eContractProduct['id'];

		$eCustomerDraft = $this->seedCustomer($eStructureAmap, self::FIRST_NAME_DRAFT);

		$eSubscription = Subscription::model()
			->select('id')
			->whereContract($eContract)
			->whereCustomer($eCustomerDraft)
			->whereStatus(Subscription::DRAFT)
			->get();

		if($eSubscription->empty()) {

			$cDistribution = DistributionHolderLib::getUpcomingByProducer($this->producer($eContract))
				->find(fn(Distribution $eDistribution) => $eDistribution['shopDate']['deliveryDate'] <= $eContract['endAt']);

			$eSubscription = $this->subscribe(
				$eStructureAmap,
				$eContract,
				$this->post($eContract, $eCustomerDraft, ContractProductLib::getByContract($eContract)->first()['product'], $this->point($eStructureAmap), $cDistribution->getIds())
			);

		}

		$this->lockDraft = $eSubscription['id'];

	}

	private function seedCustomer(\structure\Structure $eStructureAmap, string $firstName): \selling\Customer {

		$eCustomer = \selling\Customer::model()
			->select('id')
			->whereStructure($eStructureAmap)
			->whereFirstName($firstName)
			->whereLastName('zzTest G2')
			->sort(['id' => SORT_ASC])
			->get();

		if($eCustomer->empty()) {
			$eCustomer = $this->customer($eStructureAmap, $firstName);
		}

		return $eCustomer;

	}

	private function assertLock(): bool {

		if($this->assertRace() === FALSE) {
			return FALSE;
		}

		if($this->lockFailure !== NULL) {
			$this->assertFail('semis du test refusé : '.$this->lockFailure);
			return FALSE;
		}

		return TRUE;

	}

	public function testCancelJudgesTheSalesBehindTheAmapLock(): void {

		if($this->assertLock() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $cDistribution] = $this->raceContext();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Résilie'), ContractProductLib::getByContract($eContract)->first()['product'], $this->point($eStructureAmap), $cDistribution);

		$cSale = SaleLib::createByDistribution($this->producer($eContract), DistributionLib::getById($this->nth($cDistribution, 1)['id']));

		$this->assertEquals(1, $cSale->count(), 'témoin : la vente de la seconde date ne nait pas');

		$this->updatePreparationStatus($cSale->first(), \selling\Sale::DELIVERED);

		$eSubscriptionRead = SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection());

		$fails = [];

		$this->assertWaitsForTheLock(
			'\\amap\\DistributionLib::lockAmap(new \\structure\\Structure([\'id\' => '.$this->raceAmap.']));',
			function() use($eSubscriptionRead, $cDistribution, &$fails) {

				try {
					SubscriptionLib::cancel($eSubscriptionRead, [
						'endAt' => $this->getDeliveryDate($this->nth($cDistribution, 0)),
						'canceledReason' => 'zzTest verrou',
						'canceledBy' => Subscription::AMAP,
						'notify' => '0'
					]);
				} catch(\FailAction $action) {
					$fails = array_column(new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action)->format(), 0);
				}

			},
			'la résiliation juge les ventes à vider avant le verrou de l\'AMAP'
		);

		$this->assertTrue(in_array('Subscription::endAt.sales', $fails, TRUE), 'témoin : la vente livrée ne refuse pas la résiliation ('.json_encode($fails).')');
		$this->assertEquals(Subscription::SIGNED, SubscriptionLib::getById($eSubscription['id'], ['status'])['status'], 'témoin : la souscription est résiliée');

	}

	public function testCreateLooksForTheCustomerBehindItsLock(): void {

		if($this->assertLock() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $cDistribution] = $this->raceContext();

		$eCustomer = \selling\CustomerLib::getById($this->raceCustomer);
		$eStructureProducer = ProducerLib::getById($this->raceProducer, ['producer'])['producer'];

		$this->assertTrue(SubscriptionLib::getCustomerProducer(\selling\CustomerLib::getById($this->raceCustomer, ['user', 'email']), $eStructureProducer)->empty(), 'témoin : l\'adhérent a déjà une fiche chez le producteur');

		$input = $this->post($eContract, $eCustomer, ContractProductLib::getByContract($eContract)->first()['product'], $this->point($eStructureAmap), $cDistribution->getIds());

		$this->assertWaitsForTheLock(
			'\\selling\\Customer::model()->select(\'id\')->whereId('.$this->raceCustomer.')->getForUpdate();',
			fn() => $this->subscribe($eStructureAmap, $eContract, $input),
			'l\'inscription cherche la fiche chez le producteur sans tenir celle du collectif'
		);

		$this->assertEquals(1, Subscription::model()->whereContract($eContract)->whereCustomer($eCustomer)->count(), 'témoin : l\'inscription n\'a pas eu lieu');

	}

	public function testDeleteJudgesTheDraftOnItsLockedStatus(): void {

		if($this->assertLock() === FALSE) {
			return;
		}

		$this->connect(\user\UserLib::getByEmail(self::EMAIL_RACE, ['id'])['id']);

		$eSubscription = SubscriptionLib::getById($this->lockDraft, ['status']);

		$this->assertEquals(Subscription::DRAFT, $eSubscription['status'], 'témoin : le brouillon du test n\'en est plus un');

		// La signature validée par une autre requête après que la méthode a ouvert son instantané, où la
		// page lit encore le brouillon. Le brouillon se rétablit après l'annulation de la transaction
		// (`tearDown()`), qui peut tenir sa ligne jusque-là.
		$this->signedConcurrently = TRUE;
		$this->writeStatusConcurrently(Subscription::SIGNED);

		$this->executePage('amap/subscription:doDelete', ['id' => $this->lockDraft]);

		$this->assertTrue(Subscription::model()->whereId($this->lockDraft)->exists(), 'la suppression efface une souscription signée pendant le geste');

	}

	public function testSignJudgesTheFormulaBehindTheContractLock(): void {

		if($this->assertLock() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $cDistribution] = $this->raceContext();

		$eCustomer = \selling\CustomerLib::getById($this->raceCustomer);
		$eContractProduct = ContractProductLib::getByContract($eContract)->find(fn(ContractProduct $eContractProduct) => $eContractProduct['id'] === $this->lockContractProduct)->first();

		$this->assertTrue($eContractProduct !== NULL, 'témoin : la formule du test n\'est pas au contrat');

		$input = $this->post($eContract, $eCustomer, $eContractProduct['product'], $this->point($eStructureAmap), $cDistribution->getIds());

		// Le retrait validé par une autre requête après que la méthode a ouvert son instantané, où
		// `build()` voit encore la formule. La passe suivante la repose (`seedLock()`).
		$this->removeContractProductConcurrently();

		$eSubscription = $this->subscribe($eStructureAmap, $eContract, $input);

		$fails = [];

		try {
			SubscriptionLib::sign($eSubscription, $this->consent());
		} catch(\FailAction $action) {
			$fails = array_column(new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action)->format(), 0);
		}

		$this->assertEquals(Subscription::DRAFT, SubscriptionLib::getById($eSubscription['id'], ['status'])['status'], 'la signature s\'engage sur une formule retirée pendant l\'attente');
		$this->assertTrue(in_array('Subscription::product.selectable', $fails, TRUE), 'la signature est refusée pour une autre raison que la formule retirée : '.implode(', ', $fails));

	}

	public function tearDown(): void {

		parent::tearDown();

		if($this->signedConcurrently) {
			$this->writeStatusConcurrently(Subscription::DRAFT);
			$this->signedConcurrently = FALSE;
		}

	}

	/** La formule du test, retirée par une seconde connexion : sa ligne n'a rien qui la cite. */
	private function removeContractProductConcurrently(): void {

		$mContractProduct = ContractProduct::model();

		new \Database('amap')->exec('DELETE FROM `'.$mContractProduct->getDatabase().'`.`'.$mContractProduct->getTable().'` WHERE id = '.$this->lockContractProduct);

	}

	/** Le statut du brouillon du test, validé par une seconde connexion. */
	private function writeStatusConcurrently(string $status): void {

		$mSubscription = Subscription::model();

		$value = match($status) {
			Subscription::DRAFT => 'draft',
			Subscription::SIGNED => 'signed'
		};

		new \Database('amap')->exec('UPDATE `'.$mSubscription->getDatabase().'`.`'.$mSubscription->getTable().'` SET status = \''.$value.'\' WHERE id = '.$this->lockDraft);

	}

	/**
	 * L'AMAP, le contrat et les dates des courses, au nom du compte qui en tient le bureau et le
	 * producteur, comme `SubscriptionCancelRequestTest::raceScene()`.
	 */
	private function raceContext(): array {

		$this->connect(\user\UserLib::getByEmail(self::EMAIL_RACE, ['id'])['id']);

		$eContract = ContractLib::getById($this->raceContract, Contract::getSelection());

		$cDistribution = DistributionHolderLib::getUpcomingByProducer($this->producer($eContract))
			->find(fn(Distribution $eDistribution) => $eDistribution['shopDate']['deliveryDate'] <= $eContract['endAt']);

		$this->assertTrue($cDistribution->count() >= 2, 'témoin : le contrat des courses n\'a pas deux dates à venir');

		return [$this->getStructure($this->raceAmap), $eContract, $cDistribution];

	}

}
?>
