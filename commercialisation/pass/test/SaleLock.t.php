<?php
namespace pass;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/SaleLockFixture.php';

/**
 * La structure à l'engagement qui a un cahier actif ne vend pas d'abonnement (`OfferLib::getSaleLock()`, décidé le
 * 2026-12-29) : l'exercice de la vente ou le suivant, un cahier de tout type, même créé après l'offre. Sans cahier actif, en
 * trésorerie, sans comptabilité ou sans exercice, elle vend. Le jour est dans 2026, et la structure du décor a un exercice
 * civil par an de 2024 à 2027.
 *
 * Ce que le verrou ferme dans les écrans est dans `SaleLockGestures`, et une base qui ne s'ouvre pas dans `SaleLockUnread`.
 *
 * Lancement : dev/test package=pass file=SaleLock
 */
class SaleLockTest extends PassFixtureTest {

	use SaleLockFixture;
	use \structure\StructureConnectionFixture;

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2026-06-10 10:00:00');
		$this->resetAccounting();

		PassSetting::$isAccrualRegisterClosed = TRUE;

		$years = \financialYear\FinancialYearLib::getAll()->getColumn('startDate');
		sort($years);

		$this->assertEquals(['2024-01-01', '2025-01-01', '2026-01-01', '2027-01-01'], $years, 'décor : les exercices de la structure');

	}

	public function tearDown(): void {

		parent::tearDown();
		$this->forgetAccounting();

	}

	/** Le produit part avec la règle, que `PassFixture` éteint. */
	public function testProduct(): void {
		$this->assertTrue(new \ReflectionProperty(PassSetting::class, 'isAccrualRegisterClosed')->getDefaultValue());
	}

	public function testYears(): void {

		$cash = $this->getYearCash();
		$accrual = $this->getYearAccrual();
		$receipts = ['accountingMode' => \financialYear\FinancialYear::CASH_RECEIPTS] + $cash;

		foreach([
			'les deux exercices' => [$accrual, $accrual, Offer::LOCK_ACCRUAL],
			'l\'exercice de la vente' => [$accrual, $cash, Offer::LOCK_ACCRUAL],
			'l\'exercice suivant' => [$cash, $accrual, Offer::LOCK_ACCRUAL],
			'aucun' => [$cash, $cash, NULL],
			'aucun, au livre des recettes' => [$receipts, $receipts, NULL],
		] as $case => [$year, $yearNext, $expected]) {

			$this->setYear(2025, $accrual);
			$this->setYear(2026, $year);
			$this->setYear(2027, $yearNext);

			$locks = [$this->readLock()];

			PassSetting::$isAccrualRegisterClosed = FALSE;
			$locks[] = $this->readLock();
			PassSetting::$isAccrualRegisterClosed = TRUE;

			$this->assertEquals([$expected, NULL], $locks, $case.' à l\'engagement : la règle, puis sans elle');

		}

		$this->setYear(NULL, $cash);
		$this->setYear(2025, $accrual);
		$this->assertEquals([Offer::LOCK_ACCRUAL, NULL], [$this->readLock('2025-06-10'), $this->readLock()], 'à l\'engagement en 2025 seulement : une vente de 2025, puis une vente d\'aujourd\'hui');

	}

	/** Un cahier de chaque type ferme, désactivé il rouvre. */
	public function testRegisters(): void {

		$this->setYear(NULL, $this->getYearAccrual());

		$this->disableRegisters();
		$this->assertEquals(NULL, $this->readLock(), 'aucun cahier actif');

		foreach([
			'caisse' => [\payment\MethodLib::CASH, []],
			'chèques' => [\payment\MethodLib::CHECK, []],
			'Stripe' => [\payment\MethodLib::ONLINE_CARD, ['stripe' => 999999]],
			'SumUp' => [\payment\MethodLib::SUMUP_CARD, ['sumup' => 999999]],
		] as $case => [$method, $values]) {

			$this->createRegister($method, $values);
			$this->assertEquals(Offer::LOCK_ACCRUAL, $this->readLock(), $case.', actif');

			$this->disableRegisters();
			$this->assertEquals(NULL, $this->readLock(), $case.', désactivé');

		}

	}

	/** Le verrou se lit à la vente : un cahier créé après l'offre la ferme. */
	public function testRegisterAfterOffer(): void {

		$this->setYear(NULL, $this->getYearAccrual());
		$this->disableRegisters();
		$this->setContracts();

		$eOffer = $this->createOffer();
		$accept = function() use($eOffer): bool {
			$this->forgetAccounting();
			return $this->runOpen(fn() => $this->loadOffer($eOffer)->acceptSubscribe());
		};

		$this->assertTrue($accept(), 'sans cahier, l\'offre se vend');

		$this->createRegister();
		$this->assertFalse($accept(), 'le cahier créé, elle ne se vend plus');

	}

	public function testNotConcerned(): void {

		$this->setYear(NULL, $this->getYearAccrual());
		$this->assertEquals(Offer::LOCK_ACCRUAL, $this->readLock(), 'témoin : à l\'engagement, avec un cahier');

		$this->setAccounting(FALSE);
		$this->assertEquals(NULL, $this->readLock(), 'sans comptabilité');

		$this->setAccounting(TRUE);
		\financialYear\FinancialYear::model()->whereId('>', 0)->delete();
		$this->assertEquals(NULL, $this->readLock(), 'sans exercice');

	}

	/** Une structure hors de l'engagement tient en trésorerie un exercice qui se dit à l'engagement (`Structure::acceptAccrual()`). */
	public function testExcluded(): void {

		$this->setYear(NULL, $this->getYearAccrual());

		foreach([
			[$this->eStructure['id'], Offer::LOCK_ACCRUAL],
			// La copie publique du dépôt reçoit la liste vide (`#[\ClosedSource]`)
			...array_map(fn(int $id) => [$id, NULL], array_slice(\financialYear\FinancialYearSetting::ACCRUAL_STRUCTURE_EXCLUDED, 0, 1)),
		] as [$id, $expected]) {

			$this->forgetAccounting();

			$eStructure = new \structure\Structure(['id' => $id] + $this->eStructure->getArrayCopy());
			$eStructure['id'] = $id;
			$eStructure->conf(\structure\Feature::class)['hasAccounting'] = TRUE;

			$this->assertEquals($expected, $this->asConnected($eStructure, fn() => OfferLib::getSaleLock($eStructure)), 'structure '.$id);

		}

	}

	private function readLock(?string $date = NULL): ?string {

		$this->forgetAccounting();

		return OfferLib::getSaleLock(\structure\StructureLib::getById($this->eStructure['id']), $date);

	}

}
?>
