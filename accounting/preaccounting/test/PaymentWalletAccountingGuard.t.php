<?php
namespace preaccounting;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les gardes d'état des règlements et des mouvements de cagnotte à l'import en comptabilité refusent ce qu'elles
 * refusent : un test qui leur fait dire `TRUE` sur l'état refusé rougit.
 *
 * - `Payment::acceptAccountingIgnore()`, jouée par la route « Ne pas importer » (`preaccounting/sale:doIgnoreAccounting`) :
 *   un règlement s'écarte de l'import quand il est encaissé et que rien ne portera son écriture, ni banque, ni caisse,
 *   ni cagnotte, et qu'il n'est ni importé ni déjà écarté ;
 * - `Wallet::acceptUpdateAccount()`, jouée par la route du compte d'un mouvement de cagnotte
 *   (`preaccounting/sale:doUpdateWalletAccount`) : seul un crédit ou un débit libre (`WALLET_SOURCE_ACCOUNTS`) reçoit un
 *   compte, et seulement tant qu'il n'est pas importé ;
 * - `Payment::acceptAccountingImport()` et `Wallet::acceptAccountingImport()`, jugées sur l'élément : aucune page ni
 *   aucun Lib ne les appelle, l'import en comptabilité ne lisant cette garde que sur une opération de caisse
 *   (`ImportLib::getIgnoredReason()`).
 *
 * Chaque état refusé se pose seul sur un élément que la garde accepte, accepté d'abord : un refus ne compte que face
 * à l'acceptation du même élément. Par la route, le refus se lit sur le contrôle nommé par le cadriciel et sur la
 * ligne relue, que rien n'a écrite. Aucune de ces gardes ne lit le régime de l'exercice ni l'assujettissement : les
 * quatre régimes n'y changent rien, une seule tenue suffit.
 *
 * Décor : F2 et son administrateur, l'exercice ouvert du jour ; le client, la vente, le règlement et le mouvement de
 * cagnotte se posent dans la transaction de la méthode.
 *
 * Lancement : dev/test package=preaccounting file=PaymentWalletAccountingGuard
 */
class PaymentWalletAccountingGuardTest extends FecFixtureTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F2;

	const EMAIL_ADMIN = 'decor.f2.admin@example.org';

	/** Une empreinte d'import au format de la colonne, 20 caractères ascii. */
	const HASH = 'zzGuardHash000000001';

	public function tearDown(): void {

		parent::tearDown();

		// Le compte de cagnotte posé dans la transaction resterait en mémoire après son annulation
		\selling\ConfigurationLib::forget($this->eStructure);

	}

	/**
	 * Un règlement encaissé par chèque, ni rapproché ni importé, s'écarte ; chacun des six états refusés, posé seul,
	 * est refusé par la route sans rien écrire.
	 */
	public function testIgnoreRefusedOnEachState(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eUser = \user\UserLib::getByEmail(self::EMAIL_ADMIN);

		if($this->assertDecorPresent($eUser->notEmpty(), self::EMAIL_ADMIN.' administre la structure '.self::STRUCTURE) === FALSE) {
			return;
		}

		$refused = [
			'non encaissé' => ['status' => \payment\Payment::NOT_PAID],
			'rapproché d\'une opération bancaire' => ['cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 10.0, 'Garde de mise à l\'écart')['id']],
			'porté au cahier de caisse' => ['cash' => $this->createCash(\cash\Cash::OTHER, \cash\Cash::CREDIT, 10.0)['id']],
			'réglé par la cagnotte' => ['methodWallet' => $this->createWallet(\payment\Wallet::OUT_PAYMENT)['id']],
			'importé' => ['accountingHash' => self::HASH],
			'déjà écarté' => ['accountingIgnoredAt' => '2026-01-02 10:00:00'],
		];

		foreach($refused as $state => $values) {

			$ePayment = $this->createPaymentPaid();

			// Écriture directe, sans PaymentLib : chaque état se pose seul sur le même règlement, quand le produit les
			// pose par des gestes (rapprochement, saisie au cahier, import) qui en écrivent d'autres avec lui
			\payment\Payment::model()
				->whereId($ePayment['id'])
				->update($values);

			$thrown = $this->replayPage('preaccounting/sale', 'doIgnoreAccounting', 'POST', $eUser, ['structure' => (string)self::STRUCTURE, 'id' => (string)$ePayment['id']]);

			$this->assertRefusedBy($thrown, 'acceptAccountingIgnore', 'règlement '.$state);
			$this->assertEquals(
				$values['accountingIgnoredAt'] ?? NULL,
				$this->readPayment($ePayment)['accountingIgnoredAt'],
				'règlement '.$state.' : la mise à l\'écart ne s\'écrit pas'
			);

		}

		$ePayment = $this->createPaymentPaid();

		$thrown = $this->replayPage('preaccounting/sale', 'doIgnoreAccounting', 'POST', $eUser, ['structure' => (string)self::STRUCTURE, 'id' => (string)$ePayment['id']]);

		$this->assertTrue($thrown instanceof \ReloadAction, 'règlement encaissé sans écriture prévue : écarté, '.$this->describeThrown($thrown));
		$this->assertTrue($this->readPayment($ePayment)['accountingIgnoredAt'] !== NULL, 'règlement encaissé sans écriture prévue : la mise à l\'écart est écrite');

	}

	/**
	 * Un crédit libre de la cagnotte, non importé, reçoit son compte ; un crédit par règlement et un crédit libre
	 * importé sont refusés par la route, et leur compte reste celui d'avant.
	 */
	public function testUpdateAccountRefusedOnEachState(): void {

		$eUser = \user\UserLib::getByEmail(self::EMAIL_ADMIN);

		if($this->assertDecorPresent($eUser->notEmpty(), self::EMAIL_ADMIN.' administre la structure '.self::STRUCTURE) === FALSE) {
			return;
		}

		$refused = [
			'crédit par règlement' => [\payment\Wallet::IN_PAYMENT, []],
			'débit par règlement' => [\payment\Wallet::OUT_PAYMENT, []],
			'crédit libre importé' => [\payment\Wallet::IN_MANUAL, ['accountingHash' => self::HASH]],
		];

		foreach($refused as $state => [$source, $values]) {

			$eWallet = $this->createWallet($source);

			// Écriture directe, sans WalletLib : l'empreinte d'import ne s'écrit que par l'import, qui écrit aussi le livre journal
			if($values !== []) {
				\payment\Wallet::model()
					->whereId($eWallet['id'])
					->update($values);
			}

			$thrown = $this->replayPage('preaccounting/sale', 'doUpdateWalletAccount', 'POST', $eUser, ['structure' => (string)self::STRUCTURE, 'id' => (string)$eWallet['id'], 'accountNumber' => '758']);

			$this->assertRefusedBy($thrown, 'acceptUpdateAccount', 'mouvement '.$state);
			$this->assertEquals(NULL, $this->readWallet($eWallet)['accountNumber'], 'mouvement '.$state.' : le compte ne s\'écrit pas');

		}

		$eWallet = $this->createWallet(\payment\Wallet::IN_MANUAL);

		$thrown = $this->replayPage('preaccounting/sale', 'doUpdateWalletAccount', 'POST', $eUser, ['structure' => (string)self::STRUCTURE, 'id' => (string)$eWallet['id'], 'accountNumber' => '758']);

		$this->assertTrue($thrown instanceof \ReloadAction, 'crédit libre non importé : compte accepté, '.$this->describeThrown($thrown));
		$this->assertEquals('758', $this->readWallet($eWallet)['accountNumber'], 'crédit libre non importé : le compte est écrit');

	}

	/**
	 * Un règlement rapproché pour son montant exact s'importe ; sans source d'écriture, déjà importé, rapproché pour un
	 * autre montant sans écart choisi, ou réglé par une cagnotte dont le compte client ou le compte des bons cadeaux
	 * manque, il ne s'importe pas. La branche des articles sans compte d'une vente ou d'une facture n'est pas jouée :
	 * `Sale::hasAllAccounts()` et `Invoice::hasAllAccounts()` lisent les articles, que le témoin n'a pas.
	 */
	public function testPaymentImportRefusedOnEachState(): void {

		$this->assertTrue($this->getPaymentForImport([])->acceptAccountingImport(), 'règlement rapproché pour son montant : importable');
		$this->assertTrue($this->getPaymentForImport(['reconciliation' => new \bank\Reconciliation(['amount' => 29.0]), 'accountingDifference' => \payment\Payment::AUTOMATIC])->acceptAccountingImport(), 'règlement rapproché pour un autre montant, écart soldé : importable');

		$refused = [
			'ni rapproché, ni au cahier, ni réglé par la cagnotte' => ['reconciliation' => new \bank\Reconciliation()],
			'déjà importé' => ['accountingHash' => self::HASH],
			'rapproché pour un autre montant, sans écart choisi' => ['reconciliation' => new \bank\Reconciliation(['amount' => 29.0])],
		];

		foreach($refused as $state => $values) {
			$this->assertFalse($this->getPaymentForImport($values)->acceptAccountingImport(), 'règlement '.$state.' : refusé');
		}

		$values = [
			'reconciliation' => new \bank\Reconciliation(),
			'methodWallet' => new \payment\Wallet(['id' => 1, 'source' => \payment\Wallet::OUT_PAYMENT]),
		];

		\selling\ConfigurationLib::updateProperty($this->eStructure, 'walletCustomerAccountNumber', '4191');
		$this->assertTrue($this->getPaymentForImport($values)->acceptAccountingImport(), 'règlement par la cagnotte, compte client posé : importable');

		\selling\ConfigurationLib::updateProperty($this->eStructure, 'walletCustomerAccountNumber', NULL);
		$this->assertFalse($this->getPaymentForImport($values)->acceptAccountingImport(), 'règlement par la cagnotte sans compte client : refusé');

		// Un bon cadeau se lit sur son propre compte, et non sur celui du client, posé à l'inverse pour les distinguer
		$values['methodWallet'] = new \payment\Wallet(['id' => 1, 'source' => \payment\Wallet::IN_GIFT_VOUCHER]);

		\selling\ConfigurationLib::updateProperty($this->eStructure, 'walletGiftVoucherAccountNumber', '6234');
		$this->assertTrue($this->getPaymentForImport($values)->acceptAccountingImport(), 'règlement par bon cadeau, compte des bons posé sans compte client : importable');

		\selling\ConfigurationLib::updateProperty($this->eStructure, 'walletCustomerAccountNumber', '4191');
		\selling\ConfigurationLib::updateProperty($this->eStructure, 'walletGiftVoucherAccountNumber', NULL);
		$this->assertFalse($this->getPaymentForImport($values)->acceptAccountingImport(), 'règlement par bon cadeau sans compte des bons, compte client posé : refusé');

	}

	public function testWalletImportRefusedWhenImported(): void {

		$this->assertTrue(new \payment\Wallet(['accountingHash' => NULL])->acceptAccountingImport(), 'mouvement de cagnotte non importé : importable');
		$this->assertFalse(new \payment\Wallet(['accountingHash' => self::HASH])->acceptAccountingImport(), 'mouvement de cagnotte importé : refusé');

	}

	/** Le refus vient de la garde nommée, que `Element::validate()` écrit dans son rapport. */
	private function assertRefusedBy(\Throwable $thrown, string $guard, string $label): void {

		$this->assertTrue(
			$thrown instanceof \NotExpectedAction and str_contains($this->getRefusedText($thrown) ?? '', 'can not validate '.$guard),
			$label.' : refusé par '.$guard.', '.$this->describeThrown($thrown)
		);

	}

	/** Un règlement par chèque, encaissé, sur une vente du jour : ni rapproché, ni au cahier, ni importé. */
	private function createPaymentPaid(): \payment\Payment {

		$eSale = $this->createSale(10.0, \Clock::date(), withPayment: FALSE);

		return $this->createPayment($eSale, 10.0, $this->getMethodCheck());

	}

	private function readPayment(\payment\Payment $ePayment): \payment\Payment {

		return \payment\Payment::model()
			->select('accountingIgnoredAt')
			->whereId($ePayment['id'])
			->get();

	}

	/**
	 * Un mouvement de la cagnotte d'un client de la structure, sans compte, par le Lib comme l'écran le crée : le
	 * montant se saisit positif, `WalletLib::create()` en fait un débit selon la source, et un mouvement par règlement
	 * crée son règlement par chèque.
	 */
	private function createWallet(string $source): \payment\Wallet {

		$eWallet = new \payment\Wallet([
			'customer' => $this->getCustomer(),
			'structure' => $this->getStructureFull(),
			'source' => $source,
			'amount' => 10.0,
			'description' => 'Garde de compte',
			'createdAt' => \Clock::datetime(),
		]);

		if(in_array($source, \payment\PaymentSetting::WALLET_SOURCE_PAYMENTS)) {
			$eWallet['payment'] = new \payment\Payment([
				'method' => $this->getMethodCheck(),
				'paidAt' => \Clock::date(),
			]);
		}

		// Sans build(), qui ne vérifierait que le montant et le libellé du formulaire de crédit
		\payment\WalletLib::create($eWallet);

		return $eWallet;

	}

	private function readWallet(\payment\Wallet $eWallet): \payment\Wallet {

		return \payment\Wallet::model()
			->select('accountNumber')
			->whereId($eWallet['id'])
			->get();

	}

	/**
	 * Un règlement de facture électronique de 30,00, encaissé, rapproché pour son montant : la source qui n'exige
	 * aucun compte d'article, pour que seuls les états posés décident.
	 */
	private function getPaymentForImport(array $values): \payment\Payment {

		return new \payment\Payment($values + [
			'structure' => $this->getStructureFull(),
			'source' => \payment\Payment::INVOICING,
			'invoicing' => new \invoicing\Invoicing(),
			'invoice' => new \selling\Invoice(),
			'sale' => new \selling\Sale(),
			'amountIncludingVat' => 30.0,
			'status' => \payment\Payment::PAID,
			'cash' => new \cash\Cash(),
			'cashflow' => new \bank\Cashflow(),
			'methodWallet' => new \payment\Wallet(),
			'reconciliation' => new \bank\Reconciliation(['amount' => 30.0]),
			'accountingHash' => NULL,
			'accountingDifference' => NULL,
		]);

	}

}
?>
