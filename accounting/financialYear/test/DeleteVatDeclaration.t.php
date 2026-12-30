<?php
namespace financialYear;

/**
 * Un exercice sans écriture qui porte une déclaration de TVA déposée ne se supprime pas : `FinancialYearLib::delete()`
 * effacerait la déclaration avec lui, et avec elle ce qui dit qu'elle a été déposée (`FinancialYear::acceptDelete()`,
 * à l'image de `vat\Declaration::acceptReset()`). Rouverte pour être corrigée, elle repasse au brouillon mais garde ses
 * écritures rattrapées et ses factures déduites avant leur règlement, qui ferment la porte de la même façon. Un exercice
 * sans déclaration, ou dont la déclaration n'a jamais été déposée, se supprime toujours. `FinancialYearLib::delete()`
 * relit la règle sous verrou, pour un dépôt validé entre l'affichage et le geste.
 *
 * La porte ne lit pas l'assujettissement : la boucle des quatre régimes garde la grille du skill compta, et c'est le
 * mode de tenue qui change les statuts qu'une déclaration atteint (le livre des recettes ne comptabilise pas la sienne,
 * `vat\Declaration::acceptAccount()`).
 *
 * Décor : F1, celui de `AccountingTest`, plus un exercice suivant et sa déclaration posés par le test.
 *
 * Lancement : dev/test package=financialYear file=DeleteVatDeclaration
 */
class DeleteVatDeclarationTest extends \account\AccountingTest {

	private \structure\Structure $eStructureInitial;
	private \user\User $eUserInitial;

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2026-11-02 10:00:00');

		// La suppression lit la structure connectée et journalise au nom de l'utilisateur connecté
		$this->eStructureInitial = \structure\Structure::getConnected();
		\structure\Structure::setConnected(\structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(static::STRUCTURE)
			->get());

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(\structure\FixtureLib::AUTHOR)
			->get());

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);
		\structure\Structure::setConnected($this->eStructureInitial);

		parent::tearDown();

	}

	public function testAnExerciseWithoutDepositedDeclarationIsDeleted(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.($hasVat ? ' assujettie' : ' non assujettie');

			$eFinancialYear = $this->createFinancialYearNext($accountingMode);

			if($eFinancialYear->empty()) {
				return;
			}

			$this->assertTrue($eFinancialYear->acceptDelete(), $label.' : sans déclaration, l\'exercice se supprime');

			$eDeclaration = $this->createDeclaration($eFinancialYear, \vat\Declaration::DRAFT);

			$this->assertTrue($this->read($eFinancialYear)->acceptDelete(), $label.' : avec une déclaration jamais déposée aussi');

			FinancialYearLib::delete($eFinancialYear);

			$this->assertEquals(
				[TRUE, TRUE],
				[$this->read($eFinancialYear)->empty(), \vat\Declaration::model()->whereId($eDeclaration['id'])->exists() === FALSE],
				$label.' : l\'exercice part, et son brouillon avec lui'
			);

		});

	}

	public function testADepositedDeclarationRefusesTheDeletion(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.($hasVat ? ' assujettie' : ' non assujettie');

			// Le livre des recettes ne comptabilise pas sa déclaration : elle passe du dépôt au paiement
			$statuses = ($accountingMode === FinancialYear::CASH_RECEIPTS) ?
				[\vat\Declaration::DECLARED, \vat\Declaration::PAID] :
				[\vat\Declaration::DECLARED, \vat\Declaration::ACCOUNTED, \vat\Declaration::PAID];

			foreach($statuses as $status) {

				$eFinancialYear = $this->createFinancialYearNext($accountingMode);

				if($eFinancialYear->empty()) {
					return;
				}

				$eDeclaration = $this->createDeclaration($eFinancialYear, $status);

				$this->assertRefused($eFinancialYear, $eDeclaration, $label.', déclaration '.$status);

			}

		});

	}

	public function testAReopenedDeclarationWithItsTraceRefusesTheDeletion(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.($hasVat ? ' assujettie' : ' non assujettie');

			$eFinancialYear = $this->createFinancialYearNext($accountingMode);

			if($eFinancialYear->empty()) {
				return;
			}

			// Rouverte, la déclaration revient au brouillon avec les factures qu'elle a déduites (DeclarationLib::reopen())
			$eDeclaration = $this->createDeclaration($eFinancialYear, \vat\Declaration::DRAFT);

			$this->assertTrue($this->read($eFinancialYear)->acceptDelete(), $label.' : contrôle du décor, le brouillon seul ne retient pas l\'exercice');

			$eDeclarationPurchase = new \vat\DeclarationPurchase([
				'declaration' => $eDeclaration,
				// Aucune clé étrangère ne lie la colonne, et la porte ne lit de la trace que son existence : la facture qu'elle
				// désignerait n'entre dans aucune lecture du cas
				'invoicing' => new \invoicing\Invoicing(['id' => 1]),
				'rightOrigin' => \vat\DeclarationPurchase::USER,
				'rightDate' => $eDeclaration['from'],
				'caughtUp' => FALSE,
				'amountExcludingVat' => 100.0,
				'vat' => 20.0,
				'vatAsset' => 0.0,
				'createdAt' => \Clock::datetime(),
			]);

			// Posée sans build() ni DeclarationPurchaseLib : le décor ne veut que la trace d'une déduction déjà faite
			\vat\DeclarationPurchase::model()->insert($eDeclarationPurchase);

			$this->assertRefused($eFinancialYear, $eDeclaration, $label.', brouillon rouvert avec sa trace');

			$this->assertTrue(\vat\DeclarationPurchase::model()->whereId($eDeclarationPurchase['id'])->exists(), $label.' : la trace reste');

		});

	}

	public function testAReopenedDeclarationWithACaughtUpOperationRefusesTheDeletion(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.($hasVat ? ' assujettie' : ' non assujettie');

			$eFinancialYearPrevious = $this->findFinancialYearByYear('2026');

			if($this->assertDecorPresent($eFinancialYearPrevious->notEmpty(), 'l\'exercice 2026 de la structure du décor') === FALSE) {
				return;
			}

			$eFinancialYear = $this->createFinancialYearNext($accountingMode);

			if($eFinancialYear->empty()) {
				return;
			}

			$eDeclaration = $this->createDeclaration($eFinancialYear, \vat\Declaration::DRAFT);

			// L'écriture rattrapée vit dans un exercice précédent : celle de l'exercice lui-même le retiendrait déjà
			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYearPrevious,
				'date' => '2026-06-01',
				'occurredAt' => '2026-06-01',
				'accountNumber' => '44566',
				'accountLabel' => \account\AccountLabelLib::pad('44566'),
				'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD),
				'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
				'description' => 'Écriture rattrapée',
				'type' => \journal\Operation::DEBIT,
				'amount' => 20.0,
				'vatDeclaration' => $eDeclaration,
			]);

			// Posée par le modèle, sans OperationLib : le décor ne veut que le rattachement qu'un dépôt laisse
			\journal\Operation::model()->insert($eOperation);

			$this->assertRefused($eFinancialYear, $eDeclaration, $label.', brouillon rouvert avec une écriture rattrapée');

		});

	}

	/**
	 * `acceptDelete()` se juge hors verrou : `FinancialYearLib::delete()` relit les déclarations sous le sien, au cas où un
	 * dépôt serait validé entre l'affichage et le geste. Une seule connexion ne peut pas jouer la concurrence : le cas
	 * dépose la déclaration après que l'écran a autorisé la suppression, et c'est la relecture qui la refuse.
	 */
	public function testADeclarationDepositedSinceTheScreenRefusesTheDeletion(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.($hasVat ? ' assujettie' : ' non assujettie');

			$eFinancialYear = $this->createFinancialYearNext($accountingMode);

			if($eFinancialYear->empty()) {
				return;
			}

			$this->assertTrue($eFinancialYear->acceptDelete(), $label.' : l\'écran propose la suppression');

			// Le dépôt arrive après l'affichage
			$eDeclaration = $this->createDeclaration($eFinancialYear, \vat\Declaration::DECLARED);

			try {
				FinancialYearLib::delete($eFinancialYear);
				$this->assertFail($label.' : la suppression lève');
			} catch(\Exception $e) {
				$this->assertException($e, 'Financial year #'.$eFinancialYear['id'].' has a filed VAT declaration');
			}

			$this->assertEquals(
				[TRUE, TRUE],
				[$this->read($eFinancialYear)->notEmpty(), \vat\Declaration::model()->whereId($eDeclaration['id'])->exists()],
				$label.' : l\'exercice et sa déclaration restent'
			);

		});

	}

	/**
	 * La route `doDelete` juge `acceptDelete()` avant d'appeler `FinancialYearLib::delete()` (`Module::doDelete()`) : un
	 * refus n'efface rien.
	 */
	private function assertRefused(FinancialYear $eFinancialYear, \vat\Declaration $eDeclaration, string $label): void {

		$eFinancialYearRead = $this->read($eFinancialYear);

		$this->assertFalse($eFinancialYearRead->acceptDelete(), $label.' : l\'exercice ne se supprime pas');

		try {
			$eFinancialYearRead->validate('canDelete', 'acceptDelete');
			$this->assertFail($label.' : la route refuse');
		} catch(\NotExpectedAction) {
		}

		$this->assertEquals(
			[TRUE, TRUE],
			[$this->read($eFinancialYear)->notEmpty(), \vat\Declaration::model()->whereId($eDeclaration['id'])->exists()],
			$label.' : l\'exercice et sa déclaration restent'
		);

	}

	private function read(FinancialYear $eFinancialYear): FinancialYear {

		return FinancialYear::model()
			->select(FinancialYear::getSelection())
			->whereId($eFinancialYear['id'])
			->get();

	}

	/**
	 * La déclaration du premier mois de l'exercice. Posée sans build() ni DeclarationLib : le décor veut exactement le
	 * statut donné, que le produit n'atteint qu'après le dépôt d'une période terminée.
	 */
	private function createDeclaration(FinancialYear $eFinancialYear, string $status): \vat\Declaration {

		$from = $eFinancialYear['startDate'];
		$to = date('Y-m-t', strtotime($from));

		$eDeclaration = new \vat\Declaration([
			'from' => $from,
			'to' => $to,
			'limit' => date('Y-m-19', strtotime($to.' + 1 DAY')),
			'status' => $status,
			'declaredAt' => ($status === \vat\Declaration::DRAFT) ? NULL : \Clock::datetime(),
			'accountedAt' => (in_array($status, [\vat\Declaration::ACCOUNTED, \vat\Declaration::PAID]) and $eFinancialYear->isCashReceipts() === FALSE) ? \Clock::datetime() : NULL,
			'paidAt' => ($status === \vat\Declaration::PAID) ? \Clock::datetime() : NULL,
			'cerfa' => \vat\Declaration::CA3,
			'cerfaYear' => (int)substr($from, 0, 4),
			'financialYear' => $eFinancialYear,
			'data' => [],
		]);

		\vat\Declaration::model()->insert($eDeclaration);

		return $eDeclaration;

	}

	private function createFinancialYearNext(string $accountingMode): FinancialYear {

		$eFinancialYearLast = FinancialYearLib::getLastFinancialYear();

		if($this->assertDecorPresent($eFinancialYearLast->notEmpty(), 'un exercice dans la structure du décor') === FALSE) {
			return new FinancialYear();
		}

		$startDate = date('Y-m-d', strtotime($eFinancialYearLast['endDate'].' + 1 DAY'));

		$eFinancialYearNext = new FinancialYear(
			[
				'startDate' => $startDate,
				'endDate' => date('Y-m-d', strtotime($startDate.' + 1 YEAR - 1 DAY')),
				'status' => FinancialYear::OPEN,
				'accountingMode' => $accountingMode,
			]
			+ $eFinancialYearLast->extracts(['accountingType', 'taxSystem', 'plan', 'legalCategory'])
			+ ['createdBy' => \user\ConnectionLib::getOnline()]
		);

		// Hors Lib et hors build(), comme dans DeleteTaxReturn : FinancialYearLib::create() dupliquerait le plan comptable
		// et écrirait au journal de sécurité, que la suppression ne lit pas. L'exercice commence le lendemain du dernier,
		// le 1er janvier, et dure une année civile, ce que build() demande aussi au livre des recettes.
		FinancialYear::model()->insert($eFinancialYearNext);

		// Les exercices sont mémoïsés par structure : sans la purge, la suppression relirait la liste d'avant
		FinancialYearLib::deleteCache($this->eStructure);

		return $this->read($eFinancialYearNext);

	}

}
?>
