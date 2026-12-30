<?php
namespace asset;

/**
 * L'écriture des fiches relevées dans le tableau d'un cabinet (CabinetImportLib::import()) referme la
 * transaction de chaque fiche, qu'elle passe ou qu'elle échoue. Une exception levée dans
 * AssetLib::createFrom() laissait sa transaction ouverte sur la pile du cadriciel : les fiches suivantes
 * s'y imbriquaient, s'annonçaient créées, et la fin du script les défaisait toutes sans un mot. Une fiche
 * dont le dérogatoire du tableau était refusé restait en base, comptée refusée : la relancer la doublait.
 *
 * Une fiche refusée n'est défaite que hors de toute transaction, là où le script l'appelle : sous celle d'un
 * appelant, l'import lève. Les cas de refus ferment donc d'abord la transaction du test, et n'écrivent ensuite que
 * des fiches refusées, dont rien ne survit. D'où `CLOSED_BY_TEST` et la classe à part.
 *
 * Lancement : dev/test package=asset file=CabinetImportRollBack
 */
class CabinetImportRollBackTest extends \account\AccountingTest {

	const CLOSED_BY_TEST = TRUE;

	private \financialYear\FinancialYear $eFinancialYear;

	public function setUp(): void {

		parent::setUp();

		// L'exercice ouvert qui porte le jour : une acquisition datée d'un exercice à venir est refusée par build()
		$today = \Clock::date();
		$this->eFinancialYear = \financialYear\FinancialYearLib::getAll()->find(fn($e) => $e->isClosed() === FALSE and $e['startDate'] <= $today and $e['endDate'] >= $today, limit: 1, default: new \financialYear\FinancialYear());

		$this->eStructure['eFinancialYear'] = $this->eFinancialYear;
		\structure\Structure::setConnected($this->eStructure);

	}

	/** Une ligne de tableau, un matériel acquis au premier jour de l'exercice ouvert. */
	private function row(string $description, array $values = []): array {

		return $values + [
			'account' => '21540000',
			'accountLabel' => 'Matériel',
			'description' => $description,
			'value' => 6000.0,
			'date' => $this->eFinancialYear['startDate'],
			'startDate' => $this->eFinancialYear['startDate'],
			'economicMode' => 'linear',
			'fiscalMode' => 'linear',
			'economicDuration' => 60,
			'fiscalDuration' => 60,
		];

	}

	private function import(array $rows, \user\User $eUser): array {

		return CabinetImportLib::import($this->eStructure, $rows, $eUser, TRUE, function(string $line) {});

	}

	private function getUser(): \user\User {
		return AssetFixtureTest::getUserByStructure($this->eStructure);
	}

	private function countByDescription(string $description): int {
		return Asset::model()->whereDescription($description)->count();
	}

	/** Une fiche que l'insert refuse, faute d'auteur : sa transaction ne reste pas ouverte derrière elle. */
	public function testFailedRecordLeavesNoTransactionOpen(): void {

		if($this->assertDecorPresent($this->eFinancialYear->notEmpty(), 'un exercice ouvert qui porte le jour sur la structure '.static::STRUCTURE) === FALSE) {
			return;
		}

		$this->getTransactionModel()->closeTestTransaction();

		$counts = $this->import([$this->row('Fiche sans auteur')], new \user\User());

		$this->assertEquals(1, $counts['refused'], 'l\'insert sans auteur est refusé');
		$this->assertEquals(0, $counts['created']);
		$this->assertEquals(0, array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack')), 'aucune transaction ne reste ouverte après la fiche refusée : la suivante validerait sinon dans le vide');
		$this->assertEquals(0, $this->countByDescription('Fiche sans auteur'), 'rien ne survit au refus');

	}

	/** Un dérogatoire du tableau que build() refuse : la fiche part avec lui, comme le compte rendu le dit. */
	public function testRefusedExcessKeepsNoRecord(): void {

		if($this->assertDecorPresent($this->eFinancialYear->notEmpty(), 'un exercice ouvert qui porte le jour sur la structure '.static::STRUCTURE) === FALSE) {
			return;
		}

		// Sans dérogatoire, la fiche passerait et le cas ne jouerait rien : la même ligne s'écrit d'abord sans excessEnd
		$countsExcess = $this->import([$this->row('Fiche au dérogatoire', ['fiscalDuration' => 36])], $this->getUser());

		if($this->assertDecorPresent($countsExcess['created'] === 1, 'une fiche à la durée fiscale plus courte, créée') === FALSE) {
			return;
		}

		$this->assertTrue(Asset::model()->whereDescription('Fiche au dérogatoire')->whereIsExcess(TRUE)->exists(), 'la durée fiscale plus courte porte un dérogatoire : le cas éprouve bien sa reprise');

		$this->getTransactionModel()->closeTestTransaction();

		$counts = $this->import([$this->row('Fiche au dérogatoire refusé', ['fiscalDuration' => 36, 'excessEnd' => -1])], $this->getUser());

		$this->assertEquals(1, $counts['refused'], 'le dérogatoire négatif est refusé');
		$this->assertEquals(0, $counts['created'], 'la ligne refusée ne compte pas aussi comme créée');
		$this->assertEquals(0, array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack')), 'aucune transaction ne reste ouverte après le dérogatoire refusé');
		$this->assertEquals(0, $this->countByDescription('Fiche au dérogatoire refusé'), 'la fiche ne reste pas en base derrière une ligne comptée refusée');

	}

	/** Sous la transaction d'un appelant, la fiche refusée lève : la pile n'est pas vidée, ce qu'il a écrit tient encore. */
	public function testRefusalInCallerTransactionThrows(): void {

		if($this->assertDecorPresent($this->eFinancialYear->notEmpty(), 'un exercice ouvert qui porte le jour sur la structure '.static::STRUCTURE) === FALSE) {
			return;
		}

		$this->assertTrue(Asset::model()->inTransaction(), 'la transaction du test tient lieu de celle de l\'appelant');

		$this->import([$this->row('Fiche de l\'appelant')], $this->getUser());

		$thrown = FALSE;

		try {
			$this->import([$this->row('Fiche sans auteur')], new \user\User());
		} catch(\Exception) {
			$thrown = TRUE;
		}

		$this->assertTrue($thrown, 'le refus revient à l\'appelant');
		$this->assertTrue(Asset::model()->inTransaction(), 'sa transaction reste ouverte');
		$this->assertEquals(1, $this->countByDescription('Fiche de l\'appelant'), 'ce qu\'il a écrit avant n\'est pas défait');

		// L'annulation revient à l'appelant, comme à la page quand l'exception lui arrive
		\ModuleModel::rollBackEverything();

	}

}
?>
