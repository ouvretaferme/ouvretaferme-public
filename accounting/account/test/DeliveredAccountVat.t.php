<?php
namespace account;

/**
 * La TVA que la saisie propose sur les comptes livrés que migration/2026-12-29-comptes-sans-tva.md relie, dans chaque régime.
 *
 * Une redevance payée au 651 porte une TVA déductible et une redevance perçue au 751 une TVA collectée : la cession ou la
 * concession de droits est une prestation de services (article 256 du CGI, IV, 1°). Le 651 livré sans compte de TVA
 * proposait « Avec TVA (déductible) » à 0 %. Le 44571 n'a pas de taux au plan, celui du 751 dépend du droit concédé : la
 * saisie le laisse vide. Une structure non assujettie ne se voit proposer aucune TVA.
 *
 * Le décor relie, dans la transaction, le 651 et le 751 du plan de F1 comme le fait `MigrateLib`.
 *
 * Lancement : dev/test package=account file=DeliveredAccountVat
 */
class DeliveredAccountVatTest extends AccountingTest {

	private const DATE = '2026-03-12';

	public function testRoyaltiesProposeTheirVat(): void {

		$this->setClock(self::DATE.' 10:00:00');

		$eFinancialYear = $this->financialYearByYear('2026');

		foreach([
			'651' => AccountSetting::VAT_BUY_CLASS_ACCOUNT,
			'751' => AccountSetting::VAT_SELL_CLASS_ACCOUNT,
		] as $class => $vatClass) {

			// Sans build() : la structure n'a rien choisi, la migration écrit la valeur livrée
			Account::model()
				->whereFinancialYear($eFinancialYear)
				->whereClass((string)$class)
				->update(['vatClass' => $vatClass, 'vatRate' => NULL]);

		}

		Account::model()
			->whereFinancialYear($eFinancialYear)
			->whereClass(AccountSetting::VAT_BUY_CLASS_ACCOUNT)
			->update(['vatRate' => 20.0]);

		Account::model()
			->whereFinancialYear($eFinancialYear)
			->whereClass(AccountSetting::VAT_SELL_CLASS_ACCOUNT)
			->update(['vatRate' => NULL]);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYear) {

			$regime = $accountingMode.' / '.($hasVat ? 'assujettie' : 'non assujettie');

			$this->applyRegime($eFinancialYear, $accountingMode, $hasVat);

			AccountLib::emptyCache($this->eStructure, $eFinancialYear);

			$charge = $this->autocomplete('651', $eFinancialYear);
			$product = $this->autocomplete('751', $eFinancialYear);

			$this->assertEquals($hasVat ? \journal\Operation::VAT_STD_DEDUCTIBLE : \journal\Operation::VAT_0, $charge['vatRule'], $regime.', 651 : la règle proposée');
			$this->assertEquals($hasVat ? 20.0 : 0.0, (float)$charge['vatRate'], $regime.', 651 : le taux du 44566');

			$this->assertEquals($hasVat ? \journal\Operation::VAT_STD_COLLECTED : \journal\Operation::VAT_0, $product['vatRule'], $regime.', 751 : la règle proposée');

			if($hasVat) {
				$this->assertEquals(NULL, $product['vatRate'], $regime.', 751 : le taux reste à choisir');
			} else {
				$this->assertEquals(0.0, (float)$product['vatRate'], $regime.', 751 : aucun taux');
			}

		});

	}

	private function autocomplete(string $class, \financialYear\FinancialYear $eFinancialYear): array {

		$eAccount = AccountLib::askByClass($class, $eFinancialYear);

		$this->assertTrue($eAccount->notEmpty(), 'le '.$class.' est au plan de F1');

		AccountLib::applyVatRule($this->eStructure, new \Collection([$eAccount]), $eFinancialYear, self::DATE);

		return AccountUi::getAutocomplete($this->eStructure, $eAccount, new \Search(['withVat' => TRUE]));

	}

}
?>
