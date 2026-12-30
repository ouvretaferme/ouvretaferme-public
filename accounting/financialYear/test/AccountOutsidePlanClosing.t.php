<?php
namespace financialYear;

/**
 * Chaque exercice a son plan, et une structure peut tenir deux exercices à deux plans différents : un exercice
 * repris au plan général à côté d'un exercice au plan agricole. La page de clôture levait alors deux erreurs.
 *
 * - La balance, à la précision 3, cherchait le compte exact dans tous les plans mais ses parents dans le seul
 *   plan de l'exercice. Un compte créé sous une racine que ce plan n'a pas (3011 au plan général, qui n'a ni 30
 *   ni 301) laissait sa ligne sans compte. La ligne garde désormais son numéro et prend le libellé du compte que
 *   le plan de l'exercice porte sous elle, jamais celui d'un autre plan (décidé le 2026-12-17 : la racine 30 du
 *   plan agricole dit d'utiliser les comptes 31). Sans compte sous elle, elle n'a pas de libellé.
 * - Le registre de la clôture lisait le compte d'une fiche au plan du dernier exercice ouvert, et non à celui
 *   de l'exercice clôturé. Une fiche sur un compte du seul plan de cet exercice perdait son libellé. Il se lit
 *   désormais au plan de l'exercice affiché, sinon son parent dans ce plan, comme au registre des
 *   amortissements. Le document et l'écran des acquisitions font de même.
 *
 * Décor : F7, dont 2026 et 2027 sont ouverts au plan agricole. 2027 passe au plan général dans la transaction.
 *
 * Lancement : dev/test package=financialYear file=AccountOutsidePlanClosing
 */
class AccountOutsidePlanClosingTest extends \asset\AssetFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F7;

	/** Un compte du plan agricole que la structure crée au plan général, sans la racine 30 que ce plan n'a pas. */
	private const CLASS_WITHOUT_ROOT = '3011';
	private const CLASS_ROOT = '30';
	private const LABEL_PRECISION_3 = '301';
	private const DESCRIPTION_WITHOUT_ROOT = 'Approvisionnements de AccountOutsidePlanClosing';

	/** Un sous-compte que la structure n'a créé qu'au plan de 2026. */
	private const CLASS_ASSET = '215499';
	private const ASSET_DESCRIPTION = 'Matériel de AccountOutsidePlanClosing';

	public function setUp(): void {

		parent::setUp();

		// Un compte porte son auteur, que SPECIAL(user) ne peuple qu'avec un utilisateur connecté
		\user\ConnectionLib::setOnline($this->getUser());

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline(new \user\User());

		parent::tearDown();

	}

	public function testBalanceNamesTheLineByTheAccountOfItsPlan(): void {

		[, $eFinancialYear2027] = $this->setUpPlans();

		if($eFinancialYear2027->empty()) {
			return;
		}

		$eAccountRoot = \account\Account::model()
			->select(['description'])
			->whereClass(self::CLASS_ROOT)
			->whereFinancialYear('!=', $eFinancialYear2027)
			->get();

		if($this->assertDecorPresent($eAccountRoot->notEmpty(), 'la racine '.self::CLASS_ROOT.' dans le plan agricole de 2026') === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYear2027, $eAccountRoot) {

			$label = $accountingMode.', '.($hasVat ? 'assujettie' : 'non assujettie');

			$this->setRegime($eFinancialYear2027, $accountingMode, $hasVat);

			$line = \journal\TrialBalanceLib::extractByAccounts(new \Search(), $eFinancialYear2027)[self::LABEL_PRECISION_3] ?? NULL;

			$this->assertEquals(self::LABEL_PRECISION_3, $line['account'] ?? NULL, $label.' : sans racine au plan de 2027, la ligne 301 garde son numéro');
			$this->assertEquals(self::DESCRIPTION_WITHOUT_ROOT, $line['accountLabel'] ?? NULL, $label.' : et prend le libellé du compte que la structure a créé dessous');
			$this->assertTrue(($line['accountLabel'] ?? NULL) !== $eAccountRoot['description'], $label.' : jamais celui de la racine 30 du plan agricole de 2026');

			$html = $this->getBalanceTBody($eFinancialYear2027);

			$this->assertTrue(str_contains($html, self::DESCRIPTION_WITHOUT_ROOT), $label.' : l\'écran de la balance affiche ce libellé');
			$this->assertTrue(str_contains($html, encode($eAccountRoot['description'])) === FALSE, $label.' : et pas celui de la racine 30 de 2026');

		});

	}

	public function testBalanceKeepsTheNumberWithoutAccountInItsPlan(): void {

		[$eFinancialYear2026, $eFinancialYear2027] = $this->setUpPlans();

		if($eFinancialYear2027->empty()) {
			return;
		}

		// Sans AccountLib::delete() : le décor pose un plan de 2027 sans aucun compte sous 301, que celui de 2026 garde
		\account\Account::model()
			->whereClass(self::CLASS_WITHOUT_ROOT)
			->whereFinancialYear($eFinancialYear2027)
			->delete();

		\account\AccountLib::emptyCache($this->eStructure, $eFinancialYear2027);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYear2027) {

			$label = $accountingMode.', '.($hasVat ? 'assujettie' : 'non assujettie');

			$this->setRegime($eFinancialYear2027, $accountingMode, $hasVat);

			$line = \journal\TrialBalanceLib::extractByAccounts(new \Search(), $eFinancialYear2027)[self::LABEL_PRECISION_3] ?? NULL;

			$this->assertEquals(self::LABEL_PRECISION_3, $line['account'] ?? NULL, $label.' : sans compte au plan de 2027, la ligne garde son numéro');
			$this->assertTrue(is_array($line) and array_key_exists('accountLabel', $line) and $line['accountLabel'] === NULL, $label.' : sans libellé, ni celui du plan de 2026');
			$this->assertEquals(10.0, $line['debit'] ?? NULL, $label.' : avec son montant');
			$this->assertTrue(\journal\TrialBalanceLib::isBalanced($eFinancialYear2027), $label.' : la balance se lit jusqu\'au bout, équilibrée');
			$this->assertTrue(str_contains($this->getBalanceTBody($eFinancialYear2027), '>'.self::LABEL_PRECISION_3.'<'), $label.' : l\'écran de la balance affiche la ligne par son numéro');

		});

	}

	public function testClosingRegisterReadsThePlanOfTheClosedFinancialYear(): void {

		[$eFinancialYear2026, $eFinancialYear2027] = $this->setUpPlans();

		if($eFinancialYear2027->empty()) {
			return;
		}

		// Écrit hors du Lib : AccountLib::create() recopie le compte dans les exercices suivants, et le cas veut
		// un compte que seul le plan de 2026 porte, comme un compte venu de l'autre plan
		$eAccount = new \account\Account([
			'class' => self::CLASS_ASSET,
			'description' => self::ASSET_DESCRIPTION,
			'custom' => TRUE,
			'financialYear' => $eFinancialYear2026,
			'createdBy' => $this->getUser(),
		]);

		\account\Account::model()->insert($eAccount);
		\account\AccountLib::emptyCache($this->eStructure, $eFinancialYear2026);

		$eAccountParent = \account\AccountLib::getLongestPrefix(self::CLASS_ASSET, $eFinancialYear2027);

		if(
			$this->assertDecorPresent(\financialYear\FinancialYearLib::getLastOpen()->is($eFinancialYear2027), '2027, dernier exercice ouvert') === FALSE or
			$this->assertDecorPresent($eAccountParent->notEmpty() and $eAccountParent['class'] !== self::CLASS_ASSET, 'un parent de '.self::CLASS_ASSET.' au plan général de 2027') === FALSE
		) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYear2026, $eFinancialYear2027, $eAccountParent) {

			$label = $accountingMode.', '.($hasVat ? 'assujettie' : 'non assujettie');

			$this->setRegime($eFinancialYear2026, $accountingMode, $hasVat);

			// Relu après le régime : la fiche lit sa tenue sur l'exercice qu'elle reçoit
			$eFinancialYear2026 = \financialYear\FinancialYearLib::getById($eFinancialYear2026['id']);

			$eAsset = self::asset($eFinancialYear2026, [
				'accountNumber' => self::CLASS_ASSET,
				'accountLabel' => self::CLASS_ASSET.'00',
				'description' => 'Fiche '.$accountingMode.($hasVat ? ' assujettie' : ''),
			]);

			$eStructure = $this->getStructure($eFinancialYear2026);
			$name = self::CLASS_ASSET.' '.self::ASSET_DESCRIPTION;

			// Le registre de la clôture, comme ClosingLib le prépare. Au livre des recettes, la clôture ne prépare
			// aucune fiche, et l'écran n'a pas ce registre
			if($accountingMode === FinancialYear::ACCOUNTING) {

				$cAsset = \asset\AssetLib::getAssetsByFinancialYear($eFinancialYear2026);
				\asset\AmortizationLib::simulate($eFinancialYear2026, $cAsset);

				foreach($cAsset as &$eAssetClosing) {
					$eAssetClosing['table'] = \asset\AmortizationLib::computeTable($eAssetClosing);
				}

				unset($eAssetClosing);

				$html = new \asset\RegisterUi()->listForClosing($eStructure, $eFinancialYear2026, $cAsset);

				$this->assertTrue(str_contains($html, '<tr id="'.$eAsset['id'].'">'), $label.' : la fiche est au registre de la clôture de 2026');
				$this->assertTrue(str_contains($html, encode($name)), $label.' : son compte se lit au plan de 2026, et non à celui de 2027, le dernier ouvert');

			}

			$cAssetAcquisition = \asset\AssetLib::getAcquisitions($eFinancialYear2026, 'asset');

			$this->assertTrue(str_contains(new \asset\RegisterUi()->getAcquisitionTable($eStructure, $cAssetAcquisition, 'asset'), encode($name)), $label.' : l\'écran des acquisitions de 2026 aussi');
			$this->assertTrue(str_contains(new \asset\RegisterUi()->getPdfTBody($eStructure, $cAssetAcquisition, 'asset'), encode(self::ASSET_DESCRIPTION)), $label.' : le document des acquisitions de 2026 aussi');

			// Au plan de 2027, qui n'a pas le sous-compte, le parent
			$eAsset2027 = \asset\AssetLib::getAssetsByFinancialYear($eFinancialYear2027)->find(fn($e) => $e->is($eAsset), limit: 1);

			$this->assertEquals($eAccountParent['class'], $eAsset2027['accountInYear']['class'] ?? NULL, $label.' : au plan de 2027, la fiche reçoit le parent de son compte');

		});

	}

	/**
	 * 2027 au plan général, où la structure crée 3011, recopié dans le plan agricole de 2026 qui a la racine 30,
	 * et une écriture de 2027 sur ce compte. Rend 2026 et 2027, 2027 vide si le décor manque.
	 */
	private function setUpPlans(): array {

		$eFinancialYear2026 = $this->financialYearByYear('2026');
		$eFinancialYear2027 = $this->financialYearByYear('2027');

		if(
			$this->assertDecorPresent($this->getUser()->notEmpty(), 'un membre de la structure '.static::STRUCTURE) === FALSE or
			$this->assertDecorPresent($eFinancialYear2026->notEmpty() and $eFinancialYear2026->isClosed() === FALSE, 'l\'exercice 2026 ouvert') === FALSE or
			$this->assertDecorPresent($eFinancialYear2027->notEmpty() and $eFinancialYear2027->isClosed() === FALSE, 'l\'exercice 2027 ouvert') === FALSE or
			$this->assertDecorPresent($eFinancialYear2026['plan'] === FinancialYear::AGRICULTURAL, '2026 au plan agricole') === FALSE
		) {
			return [$eFinancialYear2026, new FinancialYear()];
		}

		// Sans build() : FinancialYearLib::update() ne change le plan que d'un exercice sans écriture, et le cas ne
		// regarde que le plan reconstruit
		FinancialYear::model()
			->whereId($eFinancialYear2027['id'])
			->update(['plan' => FinancialYear::GENERAL]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);
		$eFinancialYear2027 = \financialYear\FinancialYearLib::getById($eFinancialYear2027['id']);

		\account\AccountLib::replacePlan($eFinancialYear2027);

		if($this->assertDecorPresent(\account\AccountLib::askByClass(self::CLASS_ROOT, $eFinancialYear2027)->empty(), 'le plan général sans racine '.self::CLASS_ROOT) === FALSE) {
			return [$eFinancialYear2026, new FinancialYear()];
		}

		$fw = new \FailWatch();

		$eAccount = new \account\Account(['createdBy' => $this->getUser()]);
		$eAccount->build(['financialYear', 'class', 'description'], [
			'financialYear' => $eFinancialYear2027['id'],
			'class' => self::CLASS_WITHOUT_ROOT,
			'description' => self::DESCRIPTION_WITHOUT_ROOT,
		]);

		$this->assertTrue($fw->ok(), 'la structure crée '.self::CLASS_WITHOUT_ROOT.' au plan général');

		\account\AccountLib::create($eAccount);

		$date = '2027-03-05';
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		$eJournalCode = \journal\JournalCodeLib::askByCode('OD');

		foreach([[self::CLASS_WITHOUT_ROOT, \journal\Operation::DEBIT], ['471', \journal\Operation::CREDIT]] as [$accountNumber, $type]) {

			// Sans build() : le décor pose l'écriture sans passer par la saisie, qui demanderait une pièce
			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYear2027,
				'date' => $date,
				'occurredAt' => $date,
				'accountNumber' => $accountNumber,
				'accountLabel' => \account\AccountLabelLib::pad($accountNumber),
				'journalCode' => $eJournalCode,
				'hash' => $hash,
				'documentDate' => $date,
				'description' => 'Écriture de AccountOutsidePlanClosing',
				'type' => $type,
				'amount' => 10.0,
			]);

			\journal\Operation::model()->insert($eOperation);

		}

		return [$eFinancialYear2026, $eFinancialYear2027];

	}

	/**
	 * L'écran de la balance de l'exercice à la précision 3, sans exercice précédent : la ligne n'a que son
	 * exercice pour libellé
	 */
	private function getBalanceTBody(FinancialYear $eFinancialYear): string {

		$balance = \journal\TrialBalanceLib::extractByAccounts(new \Search(), $eFinancialYear);

		return new \journal\BalanceUi()->getTBody($eFinancialYear, new FinancialYear(), $balance, [], new \Search(), 'web');

	}

	/** Le régime d'un exercice, que le produit ne change pas en cours d'exercice : c'est le décor qui le pose. */
	private function setRegime(FinancialYear $eFinancialYear, string $accountingMode, bool $hasVat): void {

		// Sans build() : l'écran de l'exercice refuserait de changer la tenue d'un exercice qui porte des écritures
		FinancialYear::model()->update($eFinancialYear, [
			'accountingMode' => $accountingMode,
			'accountingType' => ($accountingMode === FinancialYear::CASH_RECEIPTS) ? FinancialYear::CASH : FinancialYear::ACCRUAL,
		]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		// La page connecte l'exercice qu'elle affiche, et `Asset::properties()` lit sa tenue sur lui
		\structure\Structure::getConnected()['eFinancialYear'] = \financialYear\FinancialYearLib::getById($eFinancialYear['id']);

		\structure\ConfigurationHistory::model()
			->whereStructure($this->eStructure)
			->whereField('hasVat')
			->delete();
		\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', $hasVat, $eFinancialYear['startDate']);

	}

	/** La structure entière, avec l'exercice consulté, que la page pose toujours. */
	private function getStructure(FinancialYear $eFinancialYear): \structure\Structure {

		$eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(static::STRUCTURE)
			->get();

		$eStructure['eFinancialYear'] = $eFinancialYear;

		return $eStructure;

	}

}
?>
