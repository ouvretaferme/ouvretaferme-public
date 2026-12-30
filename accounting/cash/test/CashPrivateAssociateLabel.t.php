<?php
namespace cash;

/**
 * En société, l'apport et le retrait du cahier vont au compte courant d'un associé (`Cash::getPrivateAccount()`) et se
 * nomment ainsi : « Apport d'un associé à la caisse », « Retrait par un associé dans la caisse », dans la ligne du
 * cahier, le choix du geste, la recherche et l'export CSV. La forme est celle de l'exercice de la date de l'opération,
 * jamais celle d'aujourd'hui quand cet exercice existe, exercice clos compris. L'entreprise individuelle et une forme
 * hors de la liste des sociétés (9999) gardent l'exploitant.
 *
 * Le FEC d'un exercice clos a pu être remis : une ligne sans description y garde le libellé de l'exploitant, en
 * société comme en association ; sur un exercice ouvert, elle prend le nom de l'associé ou du membre. Rien ne s'écrit
 * sur une ligne existante : sa signature reste intacte.
 *
 * Une date hors de tout exercice garde l'exploitant, sans lire la forme de la structure connectée.
 *
 * Chaque cas parcourt les quatre régimes. Le décor tient 2025 clos et 2026 ouvert. La forme d'un exercice ne peut
 * pas être vide (`financialYear.yml`, `legalCategory` non nul) : ce cas ne se joue pas.
 *
 * Lancement : dev/test package=cash file=CashPrivateAssociateLabel
 */
class CashPrivateAssociateLabelTest extends RegisterFixtureTest {

	const NOW = '2026-11-10 10:00:00';
	const DATE_CLOSED = '2025-06-10';

	const OWNER_CREDIT = 'Apport de l\'exploitant à la caisse';
	const OWNER_DEBIT = 'Prélèvement par l\'exploitant dans la caisse';
	const ASSOCIATE_CREDIT = 'Apport d\'un associé à la caisse';
	const ASSOCIATE_DEBIT = 'Retrait par un associé dans la caisse';
	const MEMBER_CREDIT = 'Apport d\'un membre à la caisse';

	const INDIVIDUAL = \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL;
	const COMPANY = \structure\StructureSetting::CATEGORIE_JURIDIQUE_SARL;
	const OTHER = \structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE;

	protected function getMethod(): \payment\Method {
		return $this->once('method', fn() => $this->createMethod());
	}

	public function setUp(): void {

		parent::setUp();

		$this->setAdminOnline();

	}

	/**
	 * La ligne, le menu, la recherche et le libellé à la date suivent la forme de l'exercice du jour, quelle que soit
	 * celle de la structure : la société créée de fait (2200) et l'EARL sont des sociétés, la forme 9999 non.
	 */
	public function testLabelsFollowTheFinancialYearForm(): void {

		$this->eachRegimeOnDecor(function(string $label) {

			$forms = [
				[self::COMPANY, self::INDIVIDUAL, TRUE],
				[2200, self::INDIVIDUAL, TRUE],
				[\structure\StructureSetting::CATEGORIE_EARL, self::OTHER, TRUE],
				[self::INDIVIDUAL, self::COMPANY, FALSE],
				[self::OTHER, self::COMPANY, FALSE],
			];

			foreach($forms as [$legalCategoryFinancialYear, $legalCategoryToday, $isAssociate]) {

				$labelForm = $label.', exercice en '.$legalCategoryFinancialYear.', structure en '.$legalCategoryToday;

				$this->setFormFor(\financialYear\FinancialYearLib::getByDate(\Clock::date()), \financialYear\FinancialYear::AGRICULTURAL, $legalCategoryFinancialYear);
				$this->setStructureForm($legalCategoryToday);

				$eRegister = $this->createRegisterOpen(balance: 100.0, hasAccounts: FALSE);

				$texts = $isAssociate
					? [Cash::CREDIT => self::ASSOCIATE_CREDIT, Cash::DEBIT => self::ASSOCIATE_DEBIT]
					: [Cash::CREDIT => self::OWNER_CREDIT, Cash::DEBIT => self::OWNER_DEBIT];

				foreach($texts as $type => $text) {

					$this->assertEquals($text, CashUi::getText(Cash::PRIVATE, $type, date: \Clock::date()), $labelForm.', '.$type.' : le libellé à la date');
					$this->assertTrue(str_contains($this->getPlainText(CashUi::getOperation(Cash::PRIVATE, $type)), $text), $labelForm.', '.$type.' : le menu nomme '.$text);

					$eCash = $this->createValidated($eRegister, $type, \Clock::date());
					$this->assertTrue(str_contains($this->getPlainText(CashUi::getCashOperation($eCash, FALSE)), $text), $labelForm.', '.$type.' : la ligne du cahier nomme '.$text);

				}

				$this->assertEquals(
					$isAssociate ? 'Apports et retraits des associés' : 'Apports et prélèvements de l\'exploitant',
					new CashOmniboxUi(CashUi::getPrivateHolder(\Clock::date()))->getSearchFields(new Register(['isCashReceipts' => FALSE, 'usesAccounts' => FALSE]))[1]['values']['private'],
					$labelForm.' : la recherche'
				);

				$this->assertEquals(self::OWNER_CREDIT, CashUi::getText(Cash::PRIVATE, Cash::CREDIT), $labelForm.' : sans date, l\'exploitant');

			}

		});

	}

	/**
	 * Après un changement de forme, chaque ligne garde la forme de l'exercice de sa date, exercice clos compris, et non
	 * celle de la structure d'aujourd'hui. Dans les deux sens.
	 */
	public function testFormChangeBetweenFinancialYears(): void {

		$this->eachRegimeOnDecor(function(string $label) {

			foreach([[self::INDIVIDUAL, self::COMPANY], [self::COMPANY, self::INDIVIDUAL]] as [$legalCategoryClosed, $legalCategoryOpen]) {

				$labelForm = $label.', 2025 en '.$legalCategoryClosed.', 2026 et structure en '.$legalCategoryOpen;

				$this->setFormFor($this->getFinancialYearClosed(), \financialYear\FinancialYear::AGRICULTURAL, $legalCategoryClosed);
				$this->setFormFor(\financialYear\FinancialYearLib::getByDate(\Clock::date()), \financialYear\FinancialYear::AGRICULTURAL, $legalCategoryOpen);
				$this->setStructureForm($legalCategoryOpen);

				foreach([[self::DATE_CLOSED, $legalCategoryClosed], [\Clock::date(), $legalCategoryOpen]] as [$date, $legalCategory]) {

					$isAssociate = ($legalCategory === self::COMPANY);

					$this->assertEquals($isAssociate ? self::ASSOCIATE_CREDIT : self::OWNER_CREDIT, CashUi::getText(Cash::PRIVATE, Cash::CREDIT, date: $date), $labelForm.', '.$date.' : l\'apport');
					$this->assertEquals($isAssociate ? self::ASSOCIATE_DEBIT : self::OWNER_DEBIT, CashUi::getText(Cash::PRIVATE, Cash::DEBIT, date: $date), $labelForm.', '.$date.' : le retrait');

				}

			}

		});

	}

	/**
	 * Hors de tout exercice, la ligne garde le titre de l'exploitant, avant le premier exercice comme après le dernier,
	 * et le titre ne lit pas la forme de la structure : la fiche d'un registre de justificatifs la connecte sans elle
	 * (`\company\ProofRegisterLib::getForSheet()`), une structure connectée en société, témoin, ne change rien.
	 */
	public function testOutsideAnyFinancialYearKeepsTheOwner(): void {

		$this->eachRegimeOnDecor(function(string $label) {

			$this->setFormFor($this->getFinancialYearClosed(), \financialYear\FinancialYear::AGRICULTURAL, self::COMPANY);
			$this->setFormFor(\financialYear\FinancialYearLib::getByDate(\Clock::date()), \financialYear\FinancialYear::AGRICULTURAL, self::COMPANY);

			$eStructureConnected = \structure\Structure::getConnected();

			$dates = [];

			foreach(['2015-06-10', '2035-06-10'] as $date) {
				if($this->assertDecorPresent(\financialYear\FinancialYearLib::getByDate($date)->empty(), 'aucun exercice au '.$date)) {
					$dates[] = $date;
				}
			}

			$this->assertEquals(2, count($dates), $label.' : deux dates hors exercice');

			$structures = [
				'structure sans forme' => new \structure\Structure(['id' => $eStructureConnected['id'], 'version' => $eStructureConnected['version']]),
				'structure en société' => (clone $eStructureConnected)->merge(['legalCategory' => self::COMPANY]),
			];

			foreach($structures as $labelStructure => $eStructure) {

				\structure\Structure::setConnected($eStructure);

				foreach($dates as $date) {

					try {
						$this->assertEquals(self::OWNER_CREDIT, CashUi::getText(Cash::PRIVATE, Cash::CREDIT, date: $date), $label.', '.$labelStructure.', '.$date.' : l\'apport');
						$this->assertEquals(self::OWNER_DEBIT, CashUi::getText(Cash::PRIVATE, Cash::DEBIT, date: $date), $label.', '.$labelStructure.', '.$date.' : le retrait');
					} catch(\Throwable $e) {
						$this->assertTrue(FALSE, $label.', '.$labelStructure.', '.$date.' : le titre lève '.get_class($e).' '.$e->getMessage());
					}

				}

			}

			\structure\Structure::setConnected($eStructureConnected);

		});

	}

	/** L'export CSV nomme l'associé sur un exercice clos comme sur un exercice ouvert. */
	public function testCsvNamesTheAssociate(): void {

		$this->eachRegimeOnDecor(function(string $label, string $accountingMode) {

			$this->setFormFor($this->getFinancialYearClosed(), \financialYear\FinancialYear::AGRICULTURAL, self::COMPANY);
			$this->setFormFor(\financialYear\FinancialYearLib::getByDate(\Clock::date()), \financialYear\FinancialYear::AGRICULTURAL, self::COMPANY);
			$this->setStructureForm(self::INDIVIDUAL);

			foreach([self::DATE_CLOSED, \Clock::date()] as $date) {

				$eRegister = $this->createRegister($date, balance: 100.0);

				$eCashCredit = $this->createValidated($eRegister, Cash::CREDIT, $date);
				$eCashDebit = $this->createValidated($eRegister, Cash::DEBIT, $date);

				$rows = $this->getCsvTitles($date, $accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

				$this->assertEquals(self::ASSOCIATE_CREDIT, $rows[$eCashCredit['id']] ?? NULL, $label.', '.$date.' : l\'apport au CSV');
				$this->assertEquals(self::ASSOCIATE_DEBIT, $rows[$eCashDebit['id']] ?? NULL, $label.', '.$date.' : le retrait au CSV');

			}

		});

	}

	/**
	 * Le FEC d'une ligne sans description : l'exploitant sur un exercice clos, l'associé ou le membre sur un exercice
	 * ouvert. Une description saisie reste le libellé, témoin.
	 */
	public function testFecKeepsTheOwnerOnClosedFinancialYear(): void {

		$this->eachRegimeOnDecor(function(string $label) {

			$forms = [
				'société' => [\financialYear\FinancialYear::AGRICULTURAL, self::COMPANY, '455', self::ASSOCIATE_CREDIT],
				'association' => [\financialYear\FinancialYear::ASSOCIATION, self::OTHER, '102', self::MEMBER_CREDIT],
			];

			foreach($forms as $form => [$plan, $legalCategory, $accountNumber, $textOpen]) {

				$this->setFormFor($this->getFinancialYearClosed(), $plan, $legalCategory);
				$this->setFormFor(\financialYear\FinancialYearLib::getByDate(\Clock::date()), $plan, $legalCategory);
				$this->setStructureForm($legalCategory);

				foreach([[self::DATE_CLOSED, self::OWNER_CREDIT], [\Clock::date(), $textOpen]] as [$date, $text]) {

					$labelForm = $label.', '.$form.', '.$date;

					$eRegister = $this->createRegister($date);

					$eCash = $this->createValidated($eRegister, Cash::CREDIT, $date, $accountNumber);
					$eCashDescribed = $this->createValidated($eRegister, Cash::CREDIT, $date, $accountNumber, 'Apport du décor');

					$labels = $this->getFecLabels($eRegister, $date);

					$this->assertEquals($text, $labels[$eCash['id']] ?? NULL, $labelForm.' : le libellé du FEC');
					$this->assertEquals('Apport du décor', $labels[$eCashDescribed['id']] ?? NULL, $labelForm.' : la description saisie, témoin');

				}

			}

		});

	}

	/**
	 * Le titre se lit, il ne s'écrit pas : une ligne validée et signée garde ses colonnes et sa signature après la
	 * ligne du cahier, le CSV et le FEC.
	 */
	public function testSignatureUnchanged(): void {

		$this->eachRegimeOnDecor(function(string $label, string $accountingMode) {

			$this->setFormFor(\financialYear\FinancialYearLib::getByDate(\Clock::date()), \financialYear\FinancialYear::AGRICULTURAL, self::COMPANY);
			$this->setStructureForm(self::COMPANY);

			$eRegister = $this->createRegister(\Clock::date());
			$eCash = $this->createValidated($eRegister, Cash::CREDIT, \Clock::date(), '455');

			$rowBefore = $this->getRow($eCash);

			$this->assertTrue(str_contains($this->getPlainText(CashUi::getCashOperation(CashLib::getById($eCash['id']), FALSE)), self::ASSOCIATE_CREDIT), $label.' : la ligne nomme l\'associé');
			$this->assertEquals(self::ASSOCIATE_CREDIT, $this->getCsvTitles(\Clock::date(), $accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS)[$eCash['id']] ?? NULL, $label.' : le CSV nomme l\'associé');
			$this->assertEquals(self::ASSOCIATE_CREDIT, $this->getFecLabels($eRegister, \Clock::date())[$eCash['id']] ?? NULL, $label.' : le FEC nomme l\'associé');

			$this->assertEquals($rowBefore, $this->getRow($eCash), $label.' : la ligne n\'est pas réécrite');
			$this->assertEquals(\securing\Signature::INTACT, \securing\SignatureControlLib::controlReference($this->eStructure, \securing\Signature::CASH, $eCash['id'], CashLib::getSignatureData(CashLib::getById($eCash['id']))), $label.' : la signature reste intacte');

		});

	}

	/**
	 * Les quatre régimes sur 2025 et 2026, le décor vérifié, et la structure connectée rendue à la fin. Le scénario
	 * reçoit son libellé et le mode de comptabilité.
	 */
	private function eachRegimeOnDecor(\Closure $scenario): void {

		$this->setClock(self::NOW);

		$eStructureConnected = \structure\Structure::getConnected();
		$hasVatBefore = $eStructureConnected->conf()['hasVat'];

		$eFinancialYearClosed = $this->getFinancialYearClosed();
		$eFinancialYearOpen = \financialYear\FinancialYearLib::getByDate(\Clock::date());

		if(
			$this->assertDecorPresent($eFinancialYearClosed->notEmpty() and $eFinancialYearClosed->isClosed(), 'un exercice clos au '.self::DATE_CLOSED) === FALSE or
			$this->assertDecorPresent($eFinancialYearOpen->notEmpty() and $eFinancialYearOpen->isClosed() === FALSE, 'un exercice ouvert au '.\Clock::date()) === FALSE
		) {
			return;
		}

		try {

			$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eStructureConnected, $eFinancialYearClosed, $eFinancialYearOpen, $scenario) {

				\structure\Structure::setConnected($eStructureConnected);

				foreach([$eFinancialYearClosed, $eFinancialYearOpen] as $eFinancialYear) {
					$this->setAccountingModeFor($eFinancialYear, $accountingMode);
				}

				$this->setHasVat($hasVat);

				$scenario($accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA'), $accountingMode);

			});

		} finally {
			\structure\Structure::setConnected($eStructureConnected);
			$this->setHasVat($hasVatBefore);
		}

	}

	private function getFinancialYearClosed(): \financialYear\FinancialYear {
		return \financialYear\FinancialYearLib::getByDate(self::DATE_CLOSED);
	}

	/** Le plan et la forme d'un exercice, écrits en base dans la transaction. */
	private function setFormFor(\financialYear\FinancialYear $eFinancialYear, string $plan, int $legalCategory): void {

		\financialYear\FinancialYear::model()->update($eFinancialYear, [
			'plan' => $plan,
			'legalCategory' => $legalCategory,
		]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** La forme de la structure d'aujourd'hui, sur une copie de la structure connectée que le `finally` rend. */
	private function setStructureForm(int $legalCategory): void {

		$eStructureToday = clone \structure\Structure::getConnected();
		$eStructureToday['legalCategory'] = $legalCategory;

		\structure\Structure::setConnected($eStructureToday);

	}

	private function setAccountingModeFor(\financialYear\FinancialYear $eFinancialYear, string $accountingMode): void {

		\financialYear\FinancialYear::model()->update($eFinancialYear, [
			'accountingMode' => $accountingMode,
			'accountingType' => match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => \financialYear\FinancialYear::ACCRUAL,
				\financialYear\FinancialYear::CASH_RECEIPTS => \financialYear\FinancialYear::CASH,
			},
		]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** L'assujettissement de la structure, écrit en base et relu par la structure connectée, qui le mémoïse. */
	private function setHasVat(bool $hasVat): void {

		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

	}

	/**
	 * Une ligne validée sans description par défaut : c'est alors le titre qui la nomme au FEC. Le brouillon s'écrit sans
	 * `build()`, qui refuserait la date d'un exercice clos : le cas veut une ligne qui y est déjà. Le compte se pose sur
	 * le brouillon par le modèle, comme la saisie d'avant ce lot le laissait, puis la ligne se valide et se signe par
	 * le produit (`CashLib::validateUntilDate()`).
	 */
	private function createValidated(Register $eRegister, string $type, string $date, ?string $accountNumber = NULL, ?string $description = NULL): Cash {

		$eCash = new Cash([
			'register' => $eRegister,
			'date' => $date,
			'type' => $type,
			'source' => Cash::PRIVATE,
			'description' => $description,
			'amountIncludingVat' => 25.0,
			'amountExcludingVat' => NULL,
			'hasVat' => FALSE,
			'vat' => NULL,
			'vatRate' => NULL,
			'accountNumber' => $accountNumber,
		]);

		CashLib::create($eCash);

		Cash::model()->update($eCash, ['accountNumber' => $accountNumber]);

		CashLib::validateUntilDate($eRegister, $date);

		$eCashValidated = CashLib::getById($eCash['id']);

		$this->assertEquals(Cash::VALID, $eCashValidated['status'], 'la ligne du décor est validée');

		return $eCashValidated;

	}

	/** Le titre de chaque ligne du CSV du jour `$date`, indexé par la référence de la ligne. */
	private function getCsvTitles(string $date, bool $isCashReceipts): array {

		$titles = [];

		$rows = CsvLib::getExport($date, $date, $isCashReceipts);
		$header = array_shift($rows);

		$this->assertTrue(count($rows) > 0, 'le CSV du '.$date.' a des lignes, en-tête : '.json_encode($header));

		foreach($rows as $row) {
			$titles[$this->getCsvCashId($row)] = $row[4];
		}

		return $titles;

	}

	/** L'id de l'opération d'une ligne du CSV, que sa position et son cahier désignent. */
	private function getCsvCashId(array $row): int {

		return Cash::model()
			->whereRegister($row[0])
			->wherePosition($row[2])
			->getValue('id');

	}

	/** Le libellé de la contrepartie de chaque opération au FEC du jour `$date` pour ce cahier, indexé par son id. */
	private function getFecLabels(Register $eRegister, string $date): array {

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate($date, \financialYear\FinancialYearLib::getAll());

		$cCash = \preaccounting\CashLib::getForAccountingCheck($this->eStructure, new \Search(['from' => $date, 'to' => $date, 'register' => $eRegister]), FALSE);

		$fecCashLib = new \preaccounting\FecCashLib(
			\account\AccountLib::askAll($this->eStructure, $eFinancialYear),
			eStructure: $this->eStructure,
			search: new \Search([
				'cRegister' => RegisterLib::getAll(),
				'cMethod' => \payment\MethodLib::getByStructure($this->eStructure, NULL, FALSE),
			]),
			cCash: $cCash,
			withWaitingAccount: TRUE,
		);

		$labels = [];

		[$lines] = $fecCashLib->generate();

		foreach($lines as $line) {

			// La contrepartie vient en premier et porte le titre ; la ligne de caisse porte le nom de l'opération
			$labels[$line[24]] ??= $line[10];

		}

		return $labels;

	}

	private function getRow(Cash $eCash): array {

		// Un élément délégué se compare par son id : l'assertion compare les objets par identité
		return array_map(
			fn($value) => ($value instanceof \Element) ? ($value->empty() ? NULL : $value['id']) : $value,
			Cash::model()
				->select(Cash::model()->getProperties())
				->whereId($eCash['id'])
				->get()
				->getArrayCopy()
		);

	}

	private function getPlainText(string $html): string {
		return html_entity_decode(strip_tags($html), ENT_QUOTES);
	}

}
?>
