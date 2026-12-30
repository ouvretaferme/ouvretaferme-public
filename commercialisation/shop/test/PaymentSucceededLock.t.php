<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/../../selling/test/DecorLockFixture.php';

/**
 * Deux traitements simultanés du même événement Stripe sur la même vente (`SaleLib::paymentSucceeded()`) : la vente
 * se verrouille en tête de la transaction, la seconde livraison attend la première, et sa lecture du règlement le voit
 * alors payé. Sans ce verrou, elle l'aurait lu impayé avant d'attendre l'écriture de la première, et tout se serait
 * rejoué : la vente reconfirmée, une seconde ligne d'historique, et les observateurs de `salePaid` rappelés
 * (abonnement, adhésion, confirmation au client).
 *
 * Rien de cela ne se voit dans un seul processus : le cas tient le premier traitement dans sa transaction, lance le
 * second dans un autre processus, guette qu'il attende un verrou, puis valide.
 * Le décor est validé pour de bon, le second processus ne voyant rien d'une transaction de test, et retiré dans un
 * `finally`, comme `selling\MarketDeviceChargeLockTest`.
 *
 * Le client et la vente s'écrivent sans numéro de document, comme dans `payment\PaymentStateLockTest` : le compteur est
 * une ligne de la structure, que se partagent tous les tests lancés au même moment. Le paiement, lui, signe la vente, et sa
 * confirmation la signe de nouveau : le verrou des décors validés (`\selling\DecorLockFixture`) couvre donc le cas entier.
 *
 * Le type de paiement de l'événement ne réveille aucun observateur : ni e-mail, ni notification, ni abonnement. La
 * ligne d'historique, écrite dans la même branche que l'appel des observateurs, compte les traitements aboutis.
 *
 * Lancement : dev/test package=shop file=PaymentSucceededLock
 */
class PaymentSucceededLockTest extends \Test {

	use \structure\StructureConnectionFixture;
	use \selling\DecorLockFixture;

	// Le nom du client du décor, qui reconnait ce qu'une passe interrompue a laissé, et le début de l'identifiant Stripe de
	// son règlement
	const CUSTOMER = 'Décor PaymentSucceededLock';
	const PAYMENT_INTENT = 'pi_payment_succeeded_lock_';

	// Un type que ni la boutique, ni l'adhésion, ni l'abonnement n'écoutent (`ShopObserverLib::salePaid()`)
	const PAYMENT_TYPE = 'payment-succeeded-lock';

	private \structure\Structure $eStructure;
	private \selling\Customer $eCustomer;

	public function init(): void {

		$this->eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);

		\user\ConnectionLib::setOnline(\user\UserLib::getById(\user\UserSetting::$apiUserId));

	}

	public function setUp(): void {

		$this->openStructure($this->eStructure);

		$this->eCustomer = new \selling\Customer();

		$this->takeDecorLock();

		// Un processus tué avant son finally laisse son décor en base : il se retire avant de commencer, quel que soit son
		// âge, aucune autre passe n'étant en cours sous le verrou
		$this->clean(\selling\Customer::model()
			->select(['id'])
			->whereStructure($this->eStructure)
			->whereLastName(self::CUSTOMER)
			->getCollection());

	}

	public function tearDown(): void {
		$this->releaseDecorLock();
	}

	public function testSecondDeliveryWaitsAndDoesNothing(): void {

		$program = NULL;

		try {

			$eSale = $this->createDecor();

			$event = [
				'id' => 'evt_payment_succeeded_lock',
				'data' => ['object' => [
					'id' => self::PAYMENT_INTENT.$eSale['id'],
					'amount_received' => (int)round($eSale['priceIncludingVat'] * 100),
					'metadata' => ['type' => self::PAYMENT_TYPE],
				]],
			];

			// Le premier traitement, tenu ouvert : son commit est celui de cette transaction
			\selling\Sale::model()->beginTransaction();

			SaleLib::paymentSucceeded($eSale, $event);

			$code = '\user\ConnectionLib::setOnline(\user\UserLib::getById('.(int)\user\UserSetting::$apiUserId.'));
				fwrite(STDOUT, \selling\Sale::model()->pdo()->query("SELECT CONNECTION_ID()")->fetchColumn()."\n");
				\shop\SaleLib::paymentSucceeded(\selling\SaleLib::getById('.(int)$eSale['id'].'), '.var_export($event, TRUE).');';

			$program = $this->startLime($code);
			$connection = (int)$program->readLine();

			$this->assertTrue($connection > 0, 'le second processus démarre');

			$query = $this->waitBlockedQuery(\selling\Sale::model(), $connection);

			$this->assertEquals(1, preg_match('/`sellingSale` AS `m1` WHERE \(\(`id` = '.(int)$eSale['id'].'\)\) LIMIT 1 FOR\sUPDATE$/', (string)$query), 'le second traitement attend la vente que le premier tient : '.var_export($query, TRUE));

			\selling\Sale::model()->commit();

			$result = $program->finish();

			$this->assertEquals(0, $result['code'], 'le second traitement va au bout : '.$result['errors']);

			$histories = \selling\History::model()
				->join(\selling\Event::model(), 'm1.event = m2.id')
				->where('m1.sale', $eSale['id'])
				->where('m2.fqn', 'shop-payment-succeeded')
				->count();

			$this->assertEquals(1, $histories, 'le paiement n\'est traité qu\'une fois');

		} finally {

			if(\selling\Sale::model()->inTransaction()) {
				\selling\Sale::model()->rollBack();
			}

			// Le second processus attendu d'abord, qu'il n'écrive pas derrière le retrait du décor
			$program?->finish();

			if($this->eCustomer->notEmpty()) {
				$this->clean(new \Collection([$this->eCustomer]));
			}

		}

		$this->assertEquals(['ventes' => 0, 'règlements' => 0, 'clients' => 0], $this->countLeft($eSale), 'le décor validé par le cas est retiré en entier');

	}

	/**
	 * Une vente de F1 à 12 € et son règlement par carte en attente, tels que la page de paiement les laisse, au numéro de
	 * document près. Le client et la vente s'écrivent sans le Lib, qui le tire : build() n'aurait à vérifier que ces
	 * valeurs, toutes du décor.
	 */
	private function createDecor(): \selling\Sale {

		$this->eCustomer = new \selling\Customer([
			'structure' => $this->eStructure,
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'firstName' => 'Client',
			'lastName' => self::CUSTOMER,
			'name' => 'Client '.self::CUSTOMER,
			'invoiceCountry' => new \user\Country(['id' => 75]),
			'deliveryCountry' => new \user\Country(['id' => 75])
		]);

		\selling\Customer::model()->insert($this->eCustomer);

		$eSale = new \selling\Sale([
			'structure' => $this->eStructure,
			'profile' => \selling\Sale::SALE,
			'customer' => $this->eCustomer,
			'type' => \selling\Customer::PRIVATE,
			'taxes' => \selling\Sale::INCLUDING,
			'hasVat' => TRUE,
			'vatApplication' => \selling\Sale::NORMAL,
			'preparationStatus' => \selling\Sale::BASKET,
			'deliveredAt' => \Clock::date(),
			'shop' => new Shop(),
			'shopDate' => new Date(),
			'priceIncludingVat' => 12.0,
			'priceExcludingVat' => 10.0
		]);

		\selling\Sale::model()->insert($eSale);

		$eSale = \selling\SaleLib::getById($eSale['id']);

		\payment\PaymentTransactionLib::replaceCollection($eSale, new \Collection([
			new \payment\Payment([
				'sale' => $eSale,
				'amountIncludingVat' => $eSale['priceIncludingVat'],
				'method' => \payment\MethodLib::getByFqn($eSale['structure'], \payment\MethodLib::ONLINE_CARD),
				'status' => \payment\Payment::NOT_PAID,
				'externalId' => self::PAYMENT_INTENT.$eSale['id'],
			]),
		]));

		return \selling\SaleLib::getById($eSale['id']);

	}

	/**
	 * Retirés par le modèle : ni une vente confirmée, ni son historique, ni un règlement payé n'ont de suppression par
	 * leur Lib. Le client part en dernier, le décor se retrouvant par lui.
	 */
	private function clean(\Collection $cCustomer): void {

		if($cCustomer->empty()) {
			return;
		}

		$cSale = \selling\Sale::model()
			->select(['id'])
			->whereStructure($this->eStructure)
			->whereCustomer('IN', $cCustomer)
			->getCollection();

		if($cSale->notEmpty()) {
			\selling\History::model()->whereSale('IN', $cSale)->delete();
			\payment\Payment::model()->whereSale('IN', $cSale)->delete();
			\selling\Item::model()->whereSale('IN', $cSale)->delete();
			\selling\Sale::model()->whereId('IN', $cSale)->delete();
		}

		\selling\Customer::model()->whereId('IN', $cCustomer)->delete();

	}

	private function countLeft(\selling\Sale $eSale): array {

		return [
			'ventes' => \selling\Sale::model()->whereCustomer($this->eCustomer)->count(),
			'règlements' => \payment\Payment::model()->whereExternalId(self::PAYMENT_INTENT.$eSale['id'])->count(),
			'clients' => \selling\Customer::model()->whereId($this->eCustomer)->count(),
		];

	}

}
?>
