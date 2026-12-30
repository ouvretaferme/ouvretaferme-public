<?php
namespace asset;

/**
 * Chaque exercice a son plan, et une immobilisation garde son numéro de compte d'un exercice à l'autre : son
 * sous-compte peut manquer au plan de l'exercice dont on ouvre le registre, quand il vient du plan d'un autre
 * exercice ou que l'exercice a été repris d'un FEC, dont le plan ne porte que les comptes écrits. Le registre
 * lisait le compte exact, et une ligne sans compte levait sur son libellé. Elle prend celui de son parent.
 *
 * Décor : F1, à l'engagement (`SaleFixtureTest`). Le sous-compte est retiré du plan dans la transaction.
 *
 * Lancement : dev/test package=asset file=AccountMissingFromPlan
 */
class AccountMissingFromPlanTest extends SaleFixtureTest {

	private const CLASS_MISSING = '213531';
	private const CLASS_PARENT = '2135';

	public function testRegisterReadsTheParent(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eFinancialYear = $this->eFinancialYear();

		$eAccount = new \account\Account([
			// SPECIAL(user) ne se peuple pas hors session web
			'createdBy' => $this->getUser(),
		]);

		$fw = new \FailWatch();

		$eAccount->build(['financialYear', 'class', 'description'], [
			'financialYear' => $eFinancialYear['id'],
			'class' => self::CLASS_MISSING,
			'description' => 'Bâtiment de test',
		]);

		$this->assertTrue($fw->ok(), 'le sous-compte passe les contrôles de saisie');

		\account\AccountLib::create($eAccount);

		$eAsset = $this->createAsset(input: ['accountNumber' => self::CLASS_MISSING, 'accountLabel' => self::CLASS_MISSING.'00', 'acquisitionDate' => '2026-02-01', 'startDate' => '2026-02-01']);

		// Sans AccountLib::delete() : le compte porte une immobilisation, et le décor pose le plan d'un autre exercice,
		// qui ne l'a jamais eu, sans rejouer une reprise
		\account\Account::model()->delete($eAccount);
		\account\AccountLib::emptyCache($this->getStructure(), $eFinancialYear);

		$eAccountParent = \account\AccountLib::askByClass(self::CLASS_PARENT, $eFinancialYear);

		if(
			$this->assertDecorPresent(\account\AccountLib::askByClass(self::CLASS_MISSING, $eFinancialYear)->empty(), 'le sous-compte absent du plan de l\'exercice') === FALSE or
			$this->assertDecorPresent($eAccountParent->notEmpty(), 'le compte parent '.self::CLASS_PARENT.' dans le plan de l\'exercice') === FALSE
		) {
			return;
		}

		$cAsset = AssetLib::getAssetsByFinancialYear($eFinancialYear);
		$row = AmortizationLib::getRegisterRow($cAsset->find(fn(Asset $e) => $e->is($eAsset), limit: 1), $eFinancialYear);

		$this->assertEquals($eAccountParent['description'], $row['accountDescription'], 'le registre prend le libellé du compte parent');

	}

}
?>
