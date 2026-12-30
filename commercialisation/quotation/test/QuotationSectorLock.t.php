<?php
namespace quotation;

require_once __DIR__.'/QuotationBaseFixture.php';

/**
 * Une cotation s'écrit sous le verrou de sa filière, celui que prend aussi la suppression de la filière.
 *
 * `build()` juge la filière et le doublon avant toute transaction : entre ce jugement et l'écriture, un autre
 * administrateur du groupe peut supprimer la filière ou écrire une homonyme, que la clé unique ne refuse pas
 * quand la cotation n'a pas d'espèce. Chaque cas joue ce geste concurrent dans la fenêtre, entre `build()` et
 * `QuotationLib::create()` ou `update()`, et vérifie que le second geste est refusé et n'écrit rien.
 *
 * Le décor vit dans la transaction du test, sur un identifiant de groupe qui n'existe pas en base.
 *
 * Lancement : dev/test package=quotation file=QuotationSectorLock
 */
class QuotationSectorLockTest extends \dev\TransactionTest {

	use QuotationBaseFixture;

	const COMMUNITY = 999704;

	protected function getTransactionModel(): \ModuleModel {
		return Quotation::model();
	}

	public function setUp(): void {

		parent::setUp();

		$this->seedSectorsBase();

	}

	private function getStructureCommunity(): \structure\Structure {
		return new \structure\Structure(['id' => self::COMMUNITY]);
	}

	private function createSector(string $name): Sector {

		SectorLib::createByCommunity($this->getStructureCommunity(), ['name' => $name]);

		return SectorLib::getByCommunity($this->getStructureCommunity())
			->find(fn(Sector $eSector) => $eSector['name'] === $name)
			->first();

	}

	/** Une cotation construite comme `CommunityLib::createQuotation()` la construit, sans l'écrire. */
	private function buildQuotation(Sector $eSector, string $name): Quotation {

		$eQuotation = new Quotation([
			'community' => $this->getStructureCommunity(),
			'aliases' => [],
			'seasonMonths' => range(1, 12),
			'position' => 0,
			'status' => Quotation::ACTIVE,
		]);

		$fw = new \FailWatch();

		$eQuotation->build(['sector', 'unit', 'plant', 'name', 'seasonMonths'], [
			'sector' => $eSector['id'],
			'unit' => CommunityLib::getUnits()->first()['id'],
			'name' => $name,
		]);

		$this->assertTrue($fw->ok(), 'le témoin : « '.$name.' » passe build()');

		return $eQuotation;

	}

	/** Le nom du refus que `$write` lève, NULL s'il n'en lève aucun. */
	private function getRefusal(\Closure $write): ?string {

		$fw = new \FailWatch();

		try {
			$write();
		} catch(\FailAction) {
		}

		foreach(['Quotation::sector.owned', 'Quotation::name.duplicate', 'Quotation::name.duplicateInactive'] as $fail) {
			if($fw->has($fail)) {
				return $fail;
			}
		}

		return NULL;

	}

	private function countByName(string $name): int {

		return Quotation::model()
			->whereCommunity($this->getStructureCommunity())
			->whereName($name)
			->count();

	}

	/** La filière supprimée après le jugement de `build()` : la cotation n'est pas écrite vers une filière disparue. */
	public function testCreateRefusedWhenSectorDeletedAfterBuild(): void {

		$eSector = $this->createSector('zzTest filière supprimée');
		$eQuotation = $this->buildQuotation($eSector, 'zzTest cotation orpheline');

		SectorLib::deleteByCommunity($this->getStructureCommunity(), $eSector);

		$this->assertEquals('Quotation::sector.owned', $this->getRefusal(fn() => QuotationLib::create($eQuotation)), 'la filière relue sous verrou n\'existe plus');
		$this->assertEquals(0, $this->countByName('zzTest cotation orpheline'), 'et aucune cotation ne pointe la filière supprimée');

	}

	/** Deux ajouts du même nom sans espèce, jugés tous deux avant que l'un n'écrive : le second est refusé. */
	public function testCreateRefusedWhenDuplicateWrittenAfterBuild(): void {

		$eSector = $this->createSector('zzTest filière doublon');

		$eQuotationFirst = $this->buildQuotation($eSector, 'zzTest homonyme');
		$eQuotationSecond = $this->buildQuotation($eSector, 'zzTest homonyme');

		$this->assertEquals(NULL, $this->getRefusal(fn() => QuotationLib::create($eQuotationFirst)), 'le premier ajout passe');
		$this->assertEquals('Quotation::name.duplicate', $this->getRefusal(fn() => QuotationLib::create($eQuotationSecond)), 'le second voit le premier sous le verrou');
		$this->assertEquals(1, $this->countByName('zzTest homonyme'), 'une seule cotation de ce nom');

	}

	/** Deux renommages vers le même nom, jugés tous deux avant que l'un n'écrive : le second est refusé. */
	public function testRenameRefusedWhenDuplicateWrittenAfterBuild(): void {

		$eSector = $this->createSector('zzTest filière renommage');

		$eQuotationFirst = $this->buildQuotation($eSector, 'zzTest premier');
		$eQuotationSecond = $this->buildQuotation($eSector, 'zzTest second');

		QuotationLib::create($eQuotationFirst);
		QuotationLib::create($eQuotationSecond);

		foreach([$eQuotationFirst, $eQuotationSecond] as $eQuotation) {

			$fw = new \FailWatch();
			$eQuotation->build(['plant', 'name'], ['name' => 'zzTest renommé']);
			$this->assertTrue($fw->ok(), 'le témoin : le renommage de #'.$eQuotation['id'].' passe build()');

		}

		$this->assertEquals(NULL, $this->getRefusal(fn() => QuotationLib::update($eQuotationFirst, ['plant', 'name'])), 'le premier renommage passe');
		$this->assertEquals('Quotation::name.duplicate', $this->getRefusal(fn() => QuotationLib::update($eQuotationSecond, ['plant', 'name'])), 'le second voit le premier sous le verrou');
		$this->assertEquals(1, $this->countByName('zzTest renommé'), 'une seule cotation de ce nom');

	}

	/**
	 * Une cotation de Ouvretaferme, construite comme le script des journaux la construit
	 * (`page/configure/journalApply.p.php`), sans `community` : elle s'écrit, sans groupe.
	 */
	public function testCreateBaseQuotationAsJournalApply(): void {

		$ePlant = \reference\Plant::model()
			->select(['id'])
			->whereFqn('courgette')
			->get();

		$eUnit = \product\Unit::model()
			->select(['id'])
			->whereStructure(NULL)
			->whereFqn('kg')
			->get();

		if($this->assertDecorPresent($ePlant->notEmpty() and $eUnit->notEmpty(), 'l\'espèce courgette et l\'unité kg du référentiel') === FALSE) {
			return;
		}

		$eQuotation = new Quotation([
			'sector' => $this->getSectorBase(Sector::VEGETABLE),
			'plant' => $ePlant,
			'name' => 'zzTest cotation de base',
			'unit' => $eUnit,
			'aliases' => [],
			'seasonMonths' => range(1, 12),
			'position' => 0,
			'status' => Quotation::ACTIVE,
		]);

		$this->assertEquals(NULL, $this->getRefusal(fn() => QuotationLib::create($eQuotation)), 'la cotation de base passe le verrou');

		$this->assertEquals(1, Quotation::model()
			->whereCommunity(NULL)
			->whereName('zzTest cotation de base')
			->count(), 'et s\'écrit sans groupe');

	}

	/** La filière désactivée par le groupe après le jugement de `build()` : la cotation n'y entre pas. */
	public function testCreateRefusedWhenSectorDisabledAfterBuild(): void {

		$eSector = $this->getSectorBase(Sector::MUSHROOM);
		$eQuotation = $this->buildQuotation($eSector, 'zzTest filière désactivée');

		SectorLib::disable($this->getStructureCommunity(), $eSector);

		$this->assertEquals('Quotation::sector.owned', $this->getRefusal(fn() => QuotationLib::create($eQuotation)), 'la filière relue sous verrou n\'est plus proposée au groupe');
		$this->assertEquals(0, $this->countByName('zzTest filière désactivée'), 'et aucune cotation n\'est écrite');

	}

	/**
	 * Une cotation du groupe rangée dans une filière que le groupe désactive ensuite garde son panneau : la
	 * filière proposée ne se rejuge que pour y entrer, comme l'étape `owned` de `build()`. Le panneau écrit
	 * `plant`, `name` et `seasonMonths` (`QuotationLib::getPropertiesUpdate()`), le doublon s'y juge toujours.
	 */
	public function testUpdateInDisabledSectorPasses(): void {

		$eSector = $this->getSectorBase(Sector::MUSHROOM);
		$eQuotation = $this->buildQuotation($eSector, 'zzTest filière désactivée ensuite');

		QuotationLib::create($eQuotation);

		SectorLib::disable($this->getStructureCommunity(), $eSector);

		$fw = new \FailWatch();
		$eQuotation->build(QuotationLib::getPropertiesUpdate(), ['name' => 'zzTest filière désactivée ensuite', 'seasonMonths' => [6, 7]]);
		$this->assertTrue($fw->ok(), 'le témoin : le panneau passe build()');

		$this->assertEquals(NULL, $this->getRefusal(fn() => QuotationLib::update($eQuotation, QuotationLib::getPropertiesUpdate())), 'la saison s\'enregistre dans la filière désactivée');

		$this->assertEquals([6, 7], Quotation::model()
			->select(['seasonMonths'])
			->whereId($eQuotation['id'])
			->get()['seasonMonths'], 'et la saison est écrite');

	}

	/**
	 * La suppression verrouille la filière avant de compter ses cotations : un compte lu avant le verrou ne verrait
	 * pas la cotation qu'un ajout concurrent écrit sous ce verrou. La lecture verrouillante attendue est celle de la
	 * ligne de la filière, relevée dans les requêtes du geste (`\Database::capture()`) : le test ne l'écrit pas
	 * lui-même. Une seconde connexion ne pourrait rien sonder, la filière créée dans la transaction du test lui
	 * restant invisible.
	 */
	public function testDeleteLocksSectorBeforeCounting(): void {

		$eSector = $this->createSector('zzTest filière comptée');

		$queries = \Database::capture(fn() => SectorLib::deleteByCommunity($this->getStructureCommunity(), $eSector));

		$positionLock = $this->findLock($queries, $eSector);
		$positionCount = $this->findQuery($queries, fn(string $query) => str_contains($query, '`'.Quotation::model()->getTable().'` AS `m1`'));

		$this->assertTrue($positionCount !== NULL, 'le contrôle du contrôle : la trace voit le compte des cotations');
		$this->assertTrue($positionLock !== NULL and $positionLock < $positionCount, 'la filière est verrouillée avant le compte de ses cotations');
		$this->assertEquals(0, Sector::model()->whereId($eSector['id'])->count(), 'et la filière est supprimée');

	}

}
?>
