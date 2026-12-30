<?php
namespace bank;

/**
 * Le rapprochement d'une facture électronique émise déclare son encaissement (fr:212) à la plateforme au commit de sa
 * transaction, et non au milieu : une étape qui lève après la déclaration défait le règlement et le rapprochement, et la
 * plateforme ne doit rien avoir reçu, sans quoi l'e-reporting tiendrait la facture pour encaissée et le nouvel essai la
 * déclarerait une seconde fois.
 *
 * Le cas d'échec rapproche une opération de deux factures émises : la première, cochée en plus (`others`), déclare son
 * encaissement, puis la pièce principale, déjà payée au-delà de son total, refuse le rapprochement
 * (`Invoicing::acceptReconciliate()`). La page finit alors par `ModuleModel::rollBackEverything()` (`Route.php`), que le
 * cas rejoue.
 *
 * La plateforme est une déclaration du test, qui garde ce qu'on lui envoie : aucun appel à Super PDP.
 *
 * Lancement : dev/test package=bank file=ReconciliationCashedAfterCommit
 */
class ReconciliationCashedAfterCommitTest extends BankFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F2;

	const AMOUNT_CASHED = 120.0;
	const AMOUNT_REFUSED = 50.0;

	/** Ce que la plateforme du cas a reçu, dans l'ordre. */
	private array $sent = [];

	/** Le nombre de fois où la connexion est lue, ce qui peut renouveler son jeton. */
	private int $connectionRead = 0;

	private bool $isExpired = FALSE;

	private int $partnerConnected;

	public function init(): void {

		parent::init();

		// Le rapprochement et la plateforme lisent la structure connectée
		$this->eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(static::STRUCTURE)
			->get();

		\structure\Structure::setConnected($this->eStructure);

	}

	public function setUp(): void {

		parent::setUp();

		$this->sent = [];
		$this->connectionRead = 0;
		$this->isExpired = FALSE;
		$this->partnerConnected = random_int(900000000, 999999999);

		$operations = array_fill_keys(\invoicing\PlatformLib::OPERATIONS, fn() => NULL);
		$operations['getValidPartner'] = function(): ?int {
			$this->connectionRead++;
			return $this->isExpired ? NULL : $this->partnerConnected;
		};
		$operations['isConnectedPartner'] = fn(int $partner): bool => ($partner === $this->partnerConnected);
		$operations['sendEvent'] = function(int $partnerId, string $status, array $options): array {
			$this->sent[] = ['partnerId' => $partnerId, 'status' => $status];
			return ['id' => 970000000 + count($this->sent)];
		};

		new \ReflectionProperty(\invoicing\PlatformLib::class, 'platform')->setValue(NULL, $operations);

	}

	public function tearDown(): void {

		new \ReflectionProperty(\invoicing\PlatformLib::class, 'platform')->setValue(NULL, NULL);

		parent::tearDown();

	}

	/** Le contrôle du décor : rapprochée seule, la facture émise déclare son encaissement au commit du rapprochement. */
	public function testCashedEventSentAtCommit(): void {

		$eInvoicing = $this->createInvoicing(self::AMOUNT_CASHED, 0.0);
		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::AMOUNT_CASHED, 'Virement reçu de la facture émise');

		ReconciliationLib::create($this->buildReconciliation($eCashflow, $eInvoicing, self::AMOUNT_CASHED));

		$this->assertEquals([[$eInvoicing['partnerId'], \invoicing\InvoicingSetting::STATUS_CASHED]], array_map(fn(array $sent) => [$sent['partnerId'], $sent['status']], $this->sent), 'l\'encaissement part une fois le rapprochement validé');
		$this->assertTrue($this->connectionRead > 0, 'après avoir lu la connexion');

	}

	/** Connexion expirée : le rapprochement passe, l'encaissement attend, et l'écran sait le dire. */
	public function testReconciliationPassesWithAnExpiredConnection(): void {

		foreach(['connexion valide' => FALSE, 'connexion expirée' => TRUE] as $case => $isExpired) {

			$this->isExpired = $isExpired;

			$eInvoicing = $this->createInvoicing(self::AMOUNT_CASHED, 0.0);
			$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::AMOUNT_CASHED, 'Virement reçu de la facture émise');

			$eReconciliation = $this->buildReconciliation($eCashflow, $eInvoicing, self::AMOUNT_CASHED);
			ReconciliationLib::create($eReconciliation);

			$this->assertEquals(1, Reconciliation::model()->whereCashflow($eCashflow)->whereInvoicing($eInvoicing)->count(), $case.' : rapprochée');
			$this->assertEquals($isExpired, \invoicing\OutgoingEventLib::isReconciliationWaitingConnection(new \Collection([$eReconciliation])), $case.' : '.($isExpired ? 'la déclaration attend' : 'la déclaration est partie'));

		}

		$this->assertEquals(1, count($this->sent), 'seul le premier encaissement part');

	}

	/**
	 * Une opération déjà rapprochée d'une facture électronique dont la déclaration attend : rapprocher le reste d'une autre
	 * pièce ne dit pas que la déclaration de celle-ci attend.
	 */
	public function testOnlyTheReconciledInvoicingsAreSaidToWait(): void {

		$this->isExpired = TRUE;

		$eInvoicing = $this->createInvoicing(self::AMOUNT_CASHED, 0.0);
		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::AMOUNT_CASHED + self::AMOUNT_REFUSED, 'Virement reçu de deux pièces');

		$eReconciliation = $this->buildReconciliation($eCashflow, $eInvoicing, self::AMOUNT_CASHED);
		ReconciliationLib::create($eReconciliation);

		$this->assertEquals(TRUE, \invoicing\OutgoingEventLib::isReconciliationWaitingConnection(new \Collection([$eReconciliation])), 'témoin : la facture électronique attend');

		$eReconciliationOther = new Reconciliation([
			'cashflow' => $eCashflow,
			'source' => Reconciliation::INVOICE,
			'invoicing' => new \invoicing\Invoicing(),
		]);

		$this->assertEquals(FALSE, \invoicing\OutgoingEventLib::isReconciliationWaitingConnection(new \Collection([$eReconciliationOther])), 'une pièce sans facture électronique');

		$eReconciliationOther['source'] = Reconciliation::INVOICING;
		$eReconciliationOther['invoicing'] = $this->createInvoicing(self::AMOUNT_REFUSED, 0.0);

		$this->assertEquals(FALSE, \invoicing\OutgoingEventLib::isReconciliationWaitingConnection(new \Collection([$eReconciliationOther])), 'une facture électronique que l\'opération ne règle pas');
		$this->assertEquals(TRUE, \invoicing\OutgoingEventLib::isReconciliationWaitingConnection(new \Collection([$eReconciliationOther, $eReconciliation])), 'les deux ensemble');

	}

	/** Une étape qui lève après la déclaration : rien ne part, ni avant la fin de la requête ni après. */
	public function testNothingSentWhenReconciliationRaises(): void {

		$eInvoicingCashed = $this->createInvoicing(self::AMOUNT_CASHED, 0.0);
		$eInvoicingRefused = $this->createInvoicing(self::AMOUNT_REFUSED, self::AMOUNT_REFUSED + 10.0);

		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::AMOUNT_CASHED + self::AMOUNT_REFUSED, 'Virement reçu de deux factures émises');

		$eReconciliation = $this->buildReconciliation($eCashflow, $eInvoicingRefused, self::AMOUNT_REFUSED);
		$eReconciliation['cReconciliationOther'] = new \Collection([$this->buildReconciliation($eCashflow, $eInvoicingCashed, self::AMOUNT_CASHED)]);

		$raised = NULL;

		try {
			ReconciliationLib::create($eReconciliation);
		} catch(\Throwable $exception) {
			$raised = $exception;
		}

		$this->assertTrue($raised !== NULL, 'contrôle du décor : la pièce principale refuse le rapprochement');
		$this->assertEquals(1, \invoicing\OutgoingEvent::model()->whereInvoicing($eInvoicingCashed)->whereStatusCode(\invoicing\InvoicingSetting::STATUS_CASHED)->count(), 'contrôle du décor : l\'encaissement de la première facture est déclaré avant que la seconde lève');
		$this->assertEquals([], $this->sent, 'la transaction n\'est pas validée : rien n\'est parti à la plateforme');

		\ModuleModel::rollBackEverything();

		$this->assertEquals(0, \invoicing\OutgoingEvent::model()->whereInvoicing($eInvoicingCashed)->whereStatusCode(\invoicing\InvoicingSetting::STATUS_CASHED)->count(), 'la déclaration est défaite avec la requête');
		$this->assertEquals([], $this->sent, 'la requête défaite, rien ne part à la plateforme');
		$this->assertEquals(0, $this->connectionRead, 'la connexion n\'est jamais lue : un jeton renouvelé dans la requête aurait été défait avec elle');

	}

	/**
	 * Une facture émise par le partenaire connecté, ventilée à un seul taux. `$paid` est ce que la plateforme la dit
	 * déjà payée : au-delà du total, elle refuse le rapprochement.
	 */
	private function createInvoicing(float $amount, float $paid): \invoicing\Invoicing {

		$partnerId = random_int(900000000, 999999999);

		$eInvoicing = new \invoicing\Invoicing([
			'partnerId' => $partnerId,
			'partner' => $this->partnerConnected,
			'direction' => \invoicing\Invoicing::OUT,
			'processingRule' => \invoicing\InvoicingSetting::PROCESSING_RULE_B2B,
			'profile' => \invoicing\Invoicing::FINAL,
			'number' => 'AI-'.$partnerId,
			'type' => 380,
			'date' => \Clock::date(),
			'status' => \invoicing\Invoicing::SYNCHRONIZED,
			'seller' => new \thirdParty\ThirdParty(),
			'buyer' => $this->getThirdParty(),
			'invoice' => new \selling\Invoice(),
			'priceExcludingVat' => $amount,
			'priceIncludingVat' => $amount,
			'netPriceIncludingVat' => $amount,
			'amountDueForPayment' => $amount,
			'paymentAmount' => $paid,
			'hasVat' => FALSE,
			'vat' => 0.0,
			'vatByRate' => [['vatRate' => 0.0, 'amount' => $amount, 'vat' => 0.0]],
			'pdpStatus' => \invoicing\InvoicingSetting::STATUS_APPROVED,
			'visible' => TRUE,
			'createdAt' => \Clock::datetime(),
		]);

		// Sans build() : `InvoicingLib` ne déclare aucune propriété de création, une facture électronique est recopiée de
		// la plateforme, jamais saisie
		\invoicing\InvoicingLib::create($eInvoicing);

		// Sans Lib : la ligne que la plateforme renvoie avec la facture, qu'aucun geste du produit ne saisit
		$eLine = new \invoicing\Line([
			'invoicing' => $eInvoicing,
			'identifier' => '1',
			'name' => 'Ligne du décor',
			'description' => '',
			'attributes' => [],
			'number' => 1.0,
			'unitPriceExcludingVat' => $amount,
			'netPriceExcludingVat' => $amount,
			'netPriceIncludingVat' => $amount,
			'vatRate' => 0.0,
			'accountNumber' => '706',
		]);

		\invoicing\Line::model()->insert($eLine);

		return \invoicing\InvoicingLib::getById($eInvoicing['id']);

	}

	private function buildReconciliation(Cashflow $eCashflow, \invoicing\Invoicing $eInvoicing, float $amount): Reconciliation {

		return new Reconciliation([
			'cashflow' => CashflowLib::getById($eCashflow['id']),
			'source' => Reconciliation::INVOICING,
			'invoicing' => $eInvoicing,
			'paymentMethod' => $this->getMethod(),
			'amount' => $amount,
		]);

	}

}
?>
