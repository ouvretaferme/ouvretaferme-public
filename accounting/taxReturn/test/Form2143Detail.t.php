<?php
namespace taxReturn;

/**
 * Le détail d'une case montre le montant du formulaire : les deux lisent TaxReturnLib::computeForm(). Le cas qui les
 * séparait est la vente d'un animal reproducteur, que le registre des immobilisations déplace entre deux cases de la
 * 2143 (notice 2142-NOT-SD, HP et HQ).
 *
 * Décor : l'exercice 2026 de F5 (`FixtureLib`), où le test achète et vend une vache dans la transaction d'AccountingTest.
 *
 * Lancement : dev/test package=taxReturn file=Form2143Detail
 */
class Form2143DetailTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	public function tearDown(): void {

		\user\ConnectionLib::setOnline(new \user\User());

		parent::tearDown();

	}

	/** Une vache achetée 1 500 € et vendue 1 800 € : HP vaut 1 800, et chaque case du détail vaut celle du formulaire. */
	public function testBreedingSaleByRegime(): void {

		$this->sellCow();

		$eStructure = $this->getStructure();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eStructure) {

			$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');
			[$eFinancialYear, $ancillary] = $this->getContext($eStructure, $accountingMode);

			$form = TaxReturnLib::getData2143($eStructure, $eFinancialYear, $hasVat, $ancillary)['taxReturn'];
			$detail = TaxReturnLib::computeForm(TaxReturnLib::FORM_2143, $eFinancialYear, TaxReturnLib::getBalances($eFinancialYear), $hasVat, $ancillary['balances']);

			$this->assertEquals(1800, $form['cases']['HP'], $label.' : le prix de la vache au formulaire');
			$this->assertTrue($form['cases']['HQ'] > 0 and $form['cases']['HQ'] <= 1500, $label.' : sa valeur comptable, amortissements déduits');
			$this->assertEquals($form, $detail, $label.' : le détail lit le même calcul');

		});

	}

	/** La 2139 et la 2033 ne déplacent rien : leur détail vaut aussi leur formulaire. */
	public function testOtherFormsByRegime(): void {

		$this->sellCow();

		$eStructure = $this->getStructure();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eStructure) {

			$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');
			[$eFinancialYear, $ancillary] = $this->getContext($eStructure, $accountingMode);
			$balances = TaxReturnLib::getBalances($eFinancialYear);

			$forms = [
				TaxReturnLib::FORM_2139 => TaxReturnLib::getData($eStructure, $eFinancialYear, $hasVat, $ancillary)['taxReturn'],
				TaxReturnLib::FORM_2065_2033 => TaxReturnLib::getData2033($eStructure, $eFinancialYear, $hasVat)['taxReturn'],
			];

			foreach($forms as $form => $taxReturn) {

				$detail = TaxReturnLib::computeForm($form, $eFinancialYear, $balances, $hasVat, $ancillary['balances']);

				// Les cases du résultat fiscal, que la 2033 ajoute à ses feuillets, n'ont pas de détail
				$taxReturn['cases'] = array_intersect_key($taxReturn['cases'], $detail['cases']);

				$this->assertEquals($taxReturn, $detail, $label.' : '.$form);
				$this->assertEquals([], $taxReturn['transfers'], $label.' : '.$form.' ne déplace rien');

			}

		});

	}

	/** HP et HQ n'ont pas de compte, et leur détail s'ouvre : le formulaire y mène. */
	public function testBreedingCases(): void {

		foreach(array_keys(Form2143_2026Lib::TRANSFERS) as $code) {
			$this->assertTrue(TaxReturnLib::isCase($code, Form2143_2026Lib::class), $code.' s\'ouvre');
		}

	}

	/**
	 * Les comptes et le montant déplacé se lisent dans la colonne de la case qui reçoit, et le montant dans l'autre pour
	 * celle qui cède : les deux colonnes rendent la case.
	 */
	public function testPanel(): void {

		$taxReturn = TaxReturnLib::compute([
			'70140000' => -6400.0,
			'75700000' => -1800.0,
			'75800000' => -320.0,
			'60600000' => 845.0,
			'65700000' => 1301.0,
			'65800000' => 95.0,
		], formClass: Form2143_2026Lib::class, transfers: ['HP' => 1800.0, 'HQ' => 1301.0]);

		// [débit, crédit] de la ligne du montant déplacé
		$expected = [
			'FL' => [NULL, 1800.0],
			'GZ' => [1800.0, NULL],
			'HP' => [NULL, 1800.0],
			'GC' => [1301.0, NULL],
			'GL' => [NULL, 1301.0],
			'HQ' => [1301.0, NULL],
			'GB' => NULL,
		];

		foreach($expected as $code => $amounts) {

			$isCredit = TaxReturnLib::isCredit($code, Form2143_2026Lib::class);
			$html = new \ReflectionMethod(Form2143Ui::class, 'getDetailTransfers')->invoke(new Form2143Ui(), $code, $taxReturn['transfers'], $isCredit);

			if($amounts === NULL) {
				$this->assertEquals('', $html, $code.' n\'a aucun montant déplacé');
				continue;
			}

			preg_match_all('/<td class="text-end t-highlight">(.*?)<\/td>/', $html, $matches);

			$this->assertEquals(array_map(fn(?float $amount) => ($amount === NULL) ? '' : \util\TextUi::money($amount), $amounts), $matches[1], $code);

			$sums = TaxReturnLib::getSums($taxReturn['accounts'][$code]);
			$balance = $sums[\journal\Operation::DEBIT] + $amounts[0] - $sums[\journal\Operation::CREDIT] - $amounts[1];

			$this->assertEquals((float)$taxReturn['cases'][$code], round($isCredit ? -$balance : $balance, 2), $code.' : les comptes et le montant déplacé font la case');

		}

	}

	private function sellCow(): void {

		$eFinancialYear = $this->financialYearByYear('2026');

		// Les écritures portent leur auteur, et le CLI n'a personne de connecté
		\user\ConnectionLib::setOnline(\asset\AssetFixtureTest::getUserByStructure($this->eStructure));

		$eAsset = \asset\AssetFixtureTest::asset($eFinancialYear, [
			'accountNumber' => '241',
			'accountLabel' => '24100000',
			'description' => 'Vache Noisette',
			'acquisitionDate' => '2026-02-01',
			'startDate' => '2026-02-01',
			'value' => 1500.0,
		]);

		\asset\AssetLib::disposeFromInput($eAsset, [
			'endedDate' => '2026-09-30',
			'amountSold' => '1800',
			'disposalReason' => \asset\Asset::SALE,
		], sale: FALSE);

		// L'exercice 2026 de F5 se tient à l'encaissement, où la pièce du prix se saisit à part de la cession
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach([[\journal\Operation::DEBIT, '512'], [\journal\Operation::CREDIT, '757']] as [$type, $accountNumber]) {

			\journal\OperationLib::createFromValues([
				'financialYear' => $eFinancialYear['id'],
				'date' => '2026-09-30',
				'accountNumber' => $accountNumber,
				'accountLabel' => \account\AccountLabelLib::pad($accountNumber),
				'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD)['id'],
				'hash' => $hash,
				'description' => 'Vente de la vache Noisette',
				'type' => $type,
				'amount' => 1800.0,
			]);

		}

	}

	private function getStructure(): \structure\Structure {

		return \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(self::STRUCTURE)
			->get();

	}

	private function getContext(\structure\Structure $eStructure, string $accountingMode): array {

		$eFinancialYear = clone $this->financialYearByYear('2026');
		$eFinancialYear['accountingMode'] = $accountingMode;

		return [$eFinancialYear, TaxReturnLib::getAncillary($eFinancialYear, \overview\ThresholdLib::getArticle75($eStructure, $eFinancialYear))];

	}

}
?>
