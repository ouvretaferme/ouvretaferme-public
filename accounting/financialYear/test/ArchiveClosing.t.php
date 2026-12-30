<?php
namespace financialYear;

/**
 * La clôture d'un exercice produit l'archive de caisse de l'exercice entier (`\cash\ArchiveLib::createForFinancialYear()`),
 * signée comme une archive produite depuis l'écran, et chaque refermeture en produit une nouvelle
 * (`ClosingLib::reclose()`). La périodicité d'archivage est au plus annuelle ou par exercice (BOI-TVA-DECLA-30-10-30,
 * § 220) : l'archive d'un exercice de dix-huit mois n'est pas refusée sur sa durée. Une période sans ligne validée n'a
 * pas d'archive.
 *
 * L'exercice entier est archivé de même, bilan de clôture compris, à chaque refermeture (`ArchiveLib::create()`) : ses
 * comptes et ses fiches ont pu changer pendant la réouverture.
 *
 * La clôture elle-même n'est pas jouée : elle régénère des documents hors de la base, que le rollback ne défait pas.
 * La refermeture, qui n'en régénère aucun, passe par la même méthode.
 *
 * Sur F7, exercice 2026 : premier exercice, sans journal de caisse.
 *
 * Lancement : dev/test package=financialYear file=ArchiveClosing
 */
class ArchiveClosingTest extends \cash\RegisterFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F7;

	private \user\User $eUserInitial;

	public function setUp(): void {

		parent::setUp();

		// createdBy est un SPECIAL(user) : l'archive date son geste de l'utilisateur connecté
		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->setAdminOnline();

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

	}

	protected function getMethod(): \payment\Method {
		return $this->once('method', fn() => $this->createMethod());
	}

	public function testLongFinancialYearIsArchived(): void {

		$this->setClock('2027-02-01 10:00:00');

		$this->assertEquals(0, \cash\Archive::model()->count(), 'aucune archive de caisse sur la structure '.static::STRUCTURE.' avant le cas');

		$this->createRegister('2026-01-01', 100.0);

		$eFinancialYear = new FinancialYear([
			'startDate' => '2025-07-01',
			'endDate' => '2026-12-31',
		]);

		\cash\ArchiveLib::createForFinancialYear($eFinancialYear);

		$cArchive = $this->getArchives();

		$this->assertEquals(1, $cArchive->count(), 'la clôture produit une archive');

		$eArchive = $cArchive->first();

		$this->assertEquals(['2025-07-01', '2026-12-31'], [$eArchive['from'], $eArchive['to']], 'sur l\'exercice entier, de dix-huit mois');
		$this->assertEquals(\securing\Signature::INTACT, \cash\ArchiveLib::getIntegrity($eArchive), 'et correspond à sa signature');

	}

	public function testFinancialYearWithoutCashHasNoArchive(): void {

		$this->setClock('2027-02-01 10:00:00');

		\cash\ArchiveLib::createForFinancialYear($this->financialYearByYear('2026'));

		$this->assertEquals(0, $this->getArchives()->count(), 'un exercice sans ligne de caisse validée n\'a pas d\'archive');

	}

	public function testRecloseProducesNewArchive(): void {

		$this->setClock('2027-02-01 10:00:00');

		$eFinancialYear = $this->financialYearByYear('2026');

		$eRegister = $this->createRegister('2026-01-01', 100.0);
		\cash\RegisterLib::close($eRegister, '2026-12-31');

		// Clos une première fois puis rouvert, l'état qu'acceptReClose() demande et que la refermeture relit sous verrou.
		// Par le modèle : la clôture produirait sa propre archive, que le cas ne compte pas
		FinancialYear::model()->update($eFinancialYear, ['closeDate' => '2027-01-15 10:00:00']);

		ClosingLib::reclose($eFinancialYear);

		$this->assertEquals(1, $this->getArchives()->count(), 'la refermeture produit une archive');
		$this->assertEquals([1, TRUE], $this->readClosingArchives($eFinancialYear), 'et une de l\'exercice, avec son bilan de clôture');

		FinancialYearLib::reopen($eFinancialYear);

		ClosingLib::reclose($eFinancialYear);

		$cArchive = $this->getArchives();

		$this->assertEquals(2, $cArchive->count(), 'une seconde refermeture en produit une seconde, la première reste');
		$this->assertEquals([2, TRUE], $this->readClosingArchives($eFinancialYear), 'de même pour celle de l\'exercice');

		foreach($cArchive as $eArchive) {
			$this->assertEquals([$eFinancialYear['startDate'], $eFinancialYear['endDate']], [$eArchive['from'], $eArchive['to']], 'chacune sur l\'exercice entier');
		}

	}

	public function testRecloseRefusedWithRegisterToClose(): void {

		$this->setClock('2027-02-01 10:00:00');

		$eFinancialYear = $this->financialYearByYear('2026');

		$eRegister = $this->createRegister('2026-03-01', 100.0);

		\cash\CashLib::create(new \cash\Cash([
			'register' => $eRegister,
			'date' => '2026-06-01',
			'type' => \cash\Cash::CREDIT,
			'source' => \cash\Cash::SELL_MANUAL,
			'amountIncludingVat' => 40.0,
			'amountExcludingVat' => NULL,
			'hasVat' => FALSE,
			'vat' => NULL,
			'vatRate' => NULL,
		]));

		$this->assertEquals(TRUE, ClosingLib::checkReclose($eFinancialYear) !== NULL, 'un cahier au brouillard sur l\'exercice empêche la refermeture');

		$refused = FALSE;

		try {
			ClosingLib::reclose($eFinancialYear);
		} catch(\FailAction) {
			$refused = TRUE;
		}

		$this->assertEquals(TRUE, $refused, 'la refermeture est refusée');
		$this->assertEquals(FinancialYear::OPEN, FinancialYearLib::getById($eFinancialYear['id'])['status'], 'avant d\'écrire le statut');
		$this->assertEquals(0, $this->getArchives()->count(), 'et sans archive');
		$this->assertEquals([0, TRUE], $this->readClosingArchives($eFinancialYear), 'ni de la caisse ni de l\'exercice');

	}

	/** Le nombre d'archives de clôture de l'exercice, et si chacune porte le bilan de clôture. */
	private function readClosingArchives(FinancialYear $eFinancialYear): array {

		$cArchive = ArchiveLib::getByFinancialYear($eFinancialYear)->find(fn(Archive $e) => $e['reason'] === Archive::CLOSING);

		return [$cArchive->count(), $cArchive->contains(fn(Archive $e) => in_array(ArchiveSetting::CLOSING, $e['cDocument']->getColumn('type')) === FALSE) === FALSE];

	}

	private function getArchives(): \Collection {

		return \cash\Archive::model()
			->select(\cash\Archive::getSelection())
			->sort(['id' => SORT_ASC])
			->getCollection(index: 'id');

	}

}
?>
