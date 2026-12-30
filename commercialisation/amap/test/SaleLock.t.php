<?php
namespace amap;

/**
 * Les ventes d'une date et la garde des ventes d'une souscription se jugent derrière un verrou :
 *
 * 1. la création des ventes d'une date (`SaleLib::createByDistribution()`) attend le verrou de la
 *    distribution, que l'annulation, le déplacement, le geste du producteur, la tâche horaire et un
 *    second onglet prennent tous, et rejuge la date derrière lui : annulée pendant l'attente, elle ne
 *    se sert pas ;
 * 2. les ventes que `SaleLib::getBlocking()` juge au changement de formule
 *    (`prepareSubscriptionFormula()`) se lisent sous leur verrou, celui que la facture et le
 *    règlement prennent, avant le jugement.
 *
 * Le premier cas est une course (`assertWaitsForTheLock()`) : un processus à part verrouille la
 * distribution, l'annule et valide pendant que la création attend. Il joue sur un décor à lui
 * (`seedCreate()`), semé hors de la transaction de la méthode pour que ce processus le voie. Le
 * second fixe l'ordre des requêtes, comme `ContractProductLockTest` : le décor des courses ne porte
 * aucune vente, et le verrou des ventes y est la lecture qui précède le jugement.
 *
 * Décor : `CompositeFixtureTest`, un contrat à quatre dates d'un panier réglé à la distribution.
 *
 * Lancement : dev/test package=amap file=SaleLock
 */
class SaleLockTest extends CompositeFixtureTest {

	const NAME_AMAP_CREATE = 'zzTest AMAP des ventes';
	const NAME_PRODUCER_CREATE = 'zzTest Ferme des ventes';
	const EMAIL_CREATE = 'zztest.ventes@example.org';

	private int $saleProducer;
	private int $saleDistribution;
	private ?string $createFailure = NULL;

	public function init(): void {

		parent::init();

		$this->seedCreate();

	}

	/**
	 * La date annulée pendant que la création attend son verrou ne se sert pas. L'annulation est
	 * validée pour que la création la lise après l'attente ; le semis rend la date active à chaque
	 * lancement.
	 */
	public function testADateCanceledWhileTheCreationWaitsIsNotServed(): void {

		if($this->createFailure !== NULL) {
			$this->assertFail('semis des ventes refusé : '.$this->createFailure);
			return;
		}

		$this->connect(\user\UserLib::getByEmail(self::EMAIL_CREATE, ['id'])['id']);

		$eProducer = Producer::model()
			->select(Producer::getSelection())
			->whereId($this->saleProducer)
			->get();

		$eDistribution = DistributionLib::getById($this->saleDistribution);

		$this->assertTrue(
			SubscriptionDistribution::model()
				->whereDistribution($eDistribution)
				->whereSaleCreatedAt(NULL)
				->exists(),
			'témoin : la date du décor n\'a aucun panier à servir, le cas ne prouverait rien'
		);

		$fw = new \FailWatch();

		$this->assertWaitsForTheLock(
			'\\amap\\Distribution::model()->select(\'id\')->whereId('.$eDistribution['id'].')->getForUpdate();'
			.'echo "LOCKED\\n";'
			.'sleep(1);'
			.'\\amap\\Distribution::model()->whereId('.$eDistribution['id'].')->update([\'status\' => \\amap\\Distribution::CANCELED]);'
			.'echo "RELEASED:", microtime(TRUE), "\\n";'
			.'\\amap\\Distribution::model()->commit();'
			.'exit;',
			fn() => $this->inStructure($eProducer['producer'], fn() => SaleLib::createByDistribution($eProducer, $eDistribution)),
			'la création des ventes n\'attend pas la date verrouillée'
		);

		$this->assertTrue($fw->has('Distribution::salesNone'), 'la création ne refuse pas la date annulée pendant qu\'elle attendait');
		$this->assertEquals(
			0,
			$this->inStructure($eProducer['producer'], fn() => \selling\Sale::model()
				->whereStructure($eProducer['producer'])
				->whereShopDate($eDistribution['shopDate'])
				->count()),
			'la date annulée pendant l\'attente a reçu ses ventes'
		);

	}

	public function testTheBlockingSalesAreJudgedBehindTheirLock(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $cDistribution] = $this->basketScene();

		$this->serve($eContract, $cDistribution, 1);

		$eProductOther = $this->formula($eContract, 7.2);

		$select = Subscription::getSelection();
		$select['contract'] = ['paymentMode', 'invoicing', 'producer' => ['producer' => ['legalCountry', 'legalPostcode']]];

		$e = Subscription::model()
			->select($select)
			->whereId($eSubscription)
			->get();

		$eSubscriptionBefore = new Subscription([
			'product' => $e['product'],
			'unitPrice' => $e['unitPrice'],
			'number' => $e['number']
		]);

		$e['product'] = $eProductOther;
		$e['unitPrice'] = 7.2;
		$e['number'] = 2.0;

		$fw = new \FailWatch();

		// La transaction de la méthode tient lieu de celle de l'appelant, `SubscriptionLib::update()`.
		$queries = \Database::capture(fn() => SaleLib::prepareSubscriptionFormula($e, $eSubscriptionBefore));

		$this->assertTrue($fw->ok(), 'témoin : le changement de formule est refusé : '.json_encode($fw->get()));

		$product = \product\Product::model()->getTable();

		// La lecture de la nouvelle formule sépare celle des ventes du jugement de `getBlocking()`, qui
		// la suit. Les lignes lues avant portent l'ancienne.
		$this->assertBefore(
			$this->findLockOn($queries, \selling\Sale::model()),
			$this->findQuery($queries, fn(string $query) => (
				str_starts_with(ltrim($query), 'SELECT') and
				str_contains($query, 'FROM `'.\product\Product::model()->getDatabase().'`.`'.$product.'`') and
				preg_match('/\b'.$eProductOther['id'].'\b/', $query) === 1
			)),
			'le jugement des ventes',
			'le verrou des ventes'
		);

	}

	private function assertBefore(?int $lock, ?int $read, string $what, string $lockName): void {

		$this->assertTrue($read !== NULL, 'la lecture qui garde l\'écriture ('.$what.') n\'est plus reconnue, le cas ne prouverait rien');
		$this->assertTrue($lock !== NULL, 'la lecture qui garde l\'écriture ('.$what.') ne prend pas '.$lockName);
		$this->assertTrue($lock !== NULL and $read !== NULL and $lock < $read, 'la lecture qui garde l\'écriture ('.$what.') se fait avant '.$lockName);

	}

	/**
	 * Deux dates à elle, où un adhérent est engagé sans vente (`seedEngaged()`), la date annulée par le cas rendue
	 * active à chaque lancement.
	 */
	private function seedCreate(): void {

		$eUserOnline = \user\ConnectionLib::getOnline();

		try {
			\structure\StructureLib::keepConnection(fn() => $this->seedCreateDecor());
		} catch(\Throwable $e) {
			$this->createFailure = $e->getMessage().' ('.$e->getFile().':'.$e->getLine().')';
		}

		$this->forgetSeed();

		\user\ConnectionLib::setOnline($eUserOnline);

	}

	private function seedCreateDecor(): void {

		$eUser = $this->seedUser(self::EMAIL_CREATE, 'Ventes');

		$eStructureAmap = $this->seedStructure(\structure\Structure::AMAP, self::NAME_AMAP_CREATE, $eUser);
		$eStructureProducer = $this->seedStructure(\structure\Structure::PRODUCER, self::NAME_PRODUCER_CREATE, $eUser);

		// Le cas précédent a annulé la date par écriture directe, comme son processus à part : elle se
		// rouvre de même, l'annulation du bureau, ses reports et ses e-mails n'ayant jamais eu lieu.
		Distribution::model()
			->whereAmap($eStructureAmap)
			->whereStatus(Distribution::CANCELED)
			->update(['status' => Distribution::ACTIVE]);

		[$eProducer, $cDistribution] = $this->seedEngaged($eUser, $eStructureAmap, $eStructureProducer, fn(array $thursdays) => [
			$thursdays[0],
			$thursdays[count($thursdays) - 1]
		]);

		$this->saleProducer = $eProducer['id'];
		$this->saleDistribution = $cDistribution->first()['id'];

	}

	/** Le contrat à quatre dates d'un panier à 3,335 €, réglé à la distribution, et la souscription de Noé. */
	private function basketScene(): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4, 3.335);

		$this->tune($eContract, ['paymentMode' => Contract::SALE]);

		$eContract = ContractLib::getById($eContract['id'], Contract::getSelection());

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Noé'), $eProduct, $ePoint, $cDistribution);

		return [$eContract, $eSubscription, $cDistribution];

	}

}
?>
