<?php
namespace account;

/**
 * Au livre des recettes, le champ de compte se cherche par un mot ou par un numéro, dans les seuls comptes du livre
 * (`\journal\CashReceiptsBookLib::getClasses()`). Un mot trouve aussi les comptes des catégories d'achat qui le portent
 * (`\company\NatureLib::getAccountsByWord()`), placés après ceux que leur nom trouve, avec leur catégorie : une
 * structure qui cherche « lubrifiant » ne connaît pas le nom du compte des carburants.
 *
 * Sur F1, exercice 2026 passé au livre des recettes, dans la transaction du test.
 *
 * Lancement : dev/test package=account file=CashReceiptsAccountSearch
 */
class CashReceiptsAccountSearchTest extends AccountingTest {

	public function testEachRegimeAWordFindsTheAccountsOfItsCategory(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$eFinancialYear = $this->setRegime($accountingMode, $hasVat);

			if($eFinancialYear->isCashReceipts() === FALSE) {
				$classes = $this->search($eFinancialYear, '401', FALSE)['classes'];
				$this->assertTrue(count(array_filter($classes, fn(string $class) => str_starts_with($class, '401'))) > 0, $regime.' : à l\'engagement, la liste n\'est pas bornée au livre');
				return;
			}

			$natures = \company\NatureLib::getAccountsByWord('lubrifiant', $eFinancialYear['plan'], $eFinancialYear['legalCategory']);
			$this->assertTrue($natures !== [], $regime.' : le mot appartient à une catégorie d\'achat');

			$result = $this->search($eFinancialYear, 'lubrifiant', FALSE, array_keys($natures));

			[$cAccountName, $cAccountNature, $naturesKept] = AccountLib::extractByNature($result['cAccount'], 'lubrifiant', $natures);

			$this->assertTrue($cAccountNature->notEmpty(), $regime.' : des comptes sont trouvés par leur catégorie');
			$this->assertEquals($cAccountNature->count(), count($naturesKept), $regime.' : chacun porte sa catégorie');

			foreach($cAccountNature as $eAccount) {
				$this->assertTrue(\journal\CashReceiptsBookLib::acceptAccount($eAccount['class'], FALSE, FALSE, $eFinancialYear['legalCategory']), $regime.' : '.$eAccount['class'].' est un compte du livre');
			}

			foreach($cAccountName as $eAccount) {
				$this->assertTrue(str_contains(toFqn($eAccount['class'].' '.$eAccount['description'], ' '), 'lubrifiant'), $regime.' : '.$eAccount['class'].' est trouvé par son nom');
			}

		});

	}

	public function testEachRegimeTheBookListsItsAccountsOnly(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($accountingMode !== \financialYear\FinancialYear::CASH_RECEIPTS) {
				return;
			}

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$eFinancialYear = $this->setRegime($accountingMode, $hasVat);

			$this->assertTrue(in_array(AccountSetting::BANK_LOANS_CLASS, $this->search($eFinancialYear, '164', FALSE)['classes'], TRUE), $regime.' : un emprunt se trouve par son numéro');

			$classes = $this->search($eFinancialYear, '', FALSE)['classes'];

			foreach($classes as $class) {
				$this->assertTrue(\journal\CashReceiptsBookLib::acceptAccount($class, FALSE, FALSE, $eFinancialYear['legalCategory']), $regime.' : '.$class.' est un compte du livre');
			}

			foreach(['401', '580', '681', '603'] as $prefix) {
				$this->assertEquals([], array_values(array_filter($classes, fn(string $class) => str_starts_with($class, $prefix))), $regime.' : aucun '.$prefix.' n\'est proposé');
			}

			$this->assertEquals([], array_values(array_filter($classes, fn(string $class) => str_starts_with($class, AccountSetting::CASH_SUB_ACCOUNT_CLASS) and $class !== AccountSetting::CASH_SUB_ACCOUNT_CLASS)), $regime.' : aucun cahier de caisse n\'est proposé');

			$classesBank = $this->search($eFinancialYear, '58', TRUE)['classes'];
			$this->assertTrue(count(array_filter($classesBank, fn(string $class) => str_starts_with($class, (string)AccountSetting::FINANCIAL_INTERNAL_TRANSFER_CLASS))) > 0, $regime.' : depuis la banque, le virement interne est proposé');

		});

	}

	/**
	 * Une opération dont le solde peut être indifféremment débiteur ou créditeur s'écrit au 467 ou au 468 (PCG,
	 * art. 1214-46), dont la somme encaissée ou payée pour un tiers en mandataire, comme au dépôt-vente (PCG,
	 * art. 621-11) : le livre propose les deux, quelle que soit la forme, depuis la saisie comme depuis la banque.
	 */
	public function testEachRegimeTheBookProposesTheThirdPartyAccounts(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($accountingMode !== \financialYear\FinancialYear::CASH_RECEIPTS) {
				return;
			}

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$eFinancialYear = $this->setRegime($accountingMode, $hasVat);

			foreach([AccountSetting::OTHER_DEBTORS_CREDITORS_ACCOUNT_SUBCLASS, AccountSetting::OTHER_CREDITORS_ACCOUNT_SUBCLASS] as $prefix) {

				foreach([FALSE, TRUE] as $fromBank) {

					$classes = array_values(array_filter($this->search($eFinancialYear, (string)$prefix, $fromBank)['classes'], fn(string $class) => str_starts_with($class, (string)$prefix)));

					$this->assertTrue($classes !== [], $regime.' : le '.$prefix.' se trouve par son numéro'.($fromBank ? ' depuis la banque' : ''));

				}

				foreach([NULL, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL, \structure\StructureSetting::CATEGORIE_JURIDIQUE_SARL, \structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE] as $legalCategory) {
					$this->assertTrue(\journal\CashReceiptsBookLib::acceptAccount((string)$prefix, FALSE, FALSE, $legalCategory), $regime.' : le '.$prefix.' est un compte du livre, forme '.($legalCategory ?? 'inconnue'));
				}

				$this->assertEquals(\journal\CashReceiptsBookLib::OTHERS, \journal\CashReceiptsBookLib::getSection(AccountLabelLib::pad((string)$prefix)), $regime.' : le '.$prefix.' est hors recettes et dépenses');
				$this->assertEquals(\journal\CashReceiptsBookLib::DEPOSITS, \journal\CashReceiptsBookLib::getOtherNature(AccountLabelLib::pad((string)$prefix)), $regime.' : le '.$prefix.' est rangé avec le dépôt-vente');

			}

		});

	}

	/**
	 * Un apport ou un retrait de l'exploitant se propose au compte que porte sa forme, la même définition que
	 * la saisie refuse ensuite (`CashReceiptsBookLib::getClasses()`). La forme se pose sur l'exercice que
	 * reçoit la recherche, qui ne lit qu'elle.
	 */
	public function testEachRegimeTheBookFollowsTheLegalForm(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($accountingMode !== \financialYear\FinancialYear::CASH_RECEIPTS) {
				return;
			}

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$eFinancialYear = $this->setRegime($accountingMode, $hasVat);
			$startsWith = fn(array $classes, string $prefix) => array_values(array_filter($classes, fn(string $class) => str_starts_with($class, $prefix)));

			$eFinancialYear['legalCategory'] = \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL;
			$classes = $this->search($eFinancialYear, '', FALSE)['classes'];

			$this->assertTrue($startsWith($classes, (string)AccountSetting::OWNER_S_ACCOUNT_CLASS) !== [], $regime.' : une entreprise individuelle se voit proposer le compte de l\'exploitant');
			$this->assertEquals([], $startsWith($classes, (string)AccountSetting::CAPITAL_CLASS), $regime.' : mais pas le capital');
			$this->assertEquals([], $startsWith($classes, AccountSetting::ASSOCIATE_ACCOUNT_CLASS), $regime.' : ni un compte courant d\'associé');

			$eFinancialYear['legalCategory'] = \structure\StructureSetting::CATEGORIE_JURIDIQUE_SARL;
			$classes = $this->search($eFinancialYear, '', FALSE)['classes'];

			$this->assertEquals([], $startsWith($classes, (string)AccountSetting::OWNER_S_ACCOUNT_CLASS), $regime.' : une société ne se voit pas proposer le compte de l\'exploitant');
			$this->assertTrue($startsWith($classes, (string)AccountSetting::CAPITAL_CLASS) !== [], $regime.' : mais le capital');

			// La société en participation est de la liste (`\cash\CashSetting::SOCIETY_LEGAL_CATEGORIES`)
			$eFinancialYear['legalCategory'] = \structure\StructureSetting::CATEGORIE_JURIDIQUE_SOCIETE_EN_PARTICIPATION;
			$classes = $this->search($eFinancialYear, '', FALSE)['classes'];

			$this->assertTrue($startsWith($classes, AccountSetting::ASSOCIATE_ACCOUNT_CLASS) !== [], $regime.' : une société en participation se voit proposer un compte courant d\'associé');

			// Une autre forme peut être une association, dont le 455 reçoit les fonds des partenaires (ANC 2018-06, art. 333-2)
			$eFinancialYear['legalCategory'] = \structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE;
			$classes = $this->search($eFinancialYear, '', FALSE)['classes'];

			foreach([(string)AccountSetting::OWNER_S_ACCOUNT_CLASS, (string)AccountSetting::CAPITAL_CLASS, AccountSetting::ASSOCIATE_ACCOUNT_CLASS] as $prefix) {
				$this->assertEquals([], $startsWith($classes, $prefix), $regime.' : une autre forme ne se voit pas proposer le '.$prefix);
			}

		});

	}

	/** @return array{cAccount: \Collection, classes: string[]} */
	private function search(\financialYear\FinancialYear $eFinancialYear, string $query, bool $fromBank, array $natureAccounts = []): array {

		$search = new \Search([
			'forReceiptAccounting' => $eFinancialYear->isCashReceipts(),
			'vatOnDebits' => FALSE,
			'fromBank' => $fromBank,
			'natureAccounts' => $natureAccounts,
			'financialYear' => $eFinancialYear,
			'visible' => TRUE,
			'status' => Account::ACTIVE,
		]);

		$cAccount = AccountLib::getAll($search, $query);

		return ['cAccount' => $cAccount, 'classes' => array_values($cAccount->getColumn('class'))];

	}

	private function setRegime(string $accountingMode, bool $hasVat): \financialYear\FinancialYear {

		$eFinancialYear = $this->financialYearByYear('2026');

		// Sans build() : l'écran de l'exercice ne change pas la tenue d'un exercice qui porte des écritures
		\financialYear\FinancialYear::model()->update($eFinancialYear, [
			'accountingMode' => $accountingMode,
			'accountingType' => match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => \financialYear\FinancialYear::ACCRUAL,
				\financialYear\FinancialYear::CASH_RECEIPTS => \financialYear\FinancialYear::CASH,
			},
		]);

		// Sans build() : l'assujettissement se choisit dans la configuration, le cas ne lit que la recherche
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		return \financialYear\FinancialYearLib::getById($eFinancialYear['id']);

	}

}
?>
