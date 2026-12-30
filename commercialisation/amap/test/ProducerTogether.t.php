<?php
namespace amap;

/**
 * Deux producteurs qui entrent au même instant dans la même AMAP s'attendent au lieu de se bloquer.
 *
 * Le plafond des producteurs se compte sous verrou (`ProducerLib::isFull()`). Dans une AMAP encore sans producteur, ce
 * verrou ne porte sur aucune ligne mais sur la place vide où chacun va écrire : les deux gestes le tenaient ensemble, et
 * chacun attendait l'autre pour entrer. Le verrou de l'AMAP, pris avant le compte, les met l'un après l'autre.
 *
 * 1. l'invitation acceptée prend l'AMAP avant de compter ses producteurs ;
 * 2. le retour d'un producteur retiré aussi.
 *
 * La course ne se joue pas à deux connexions : la place vide est celle des AMAP voisines, celle du décor comprise, et les
 * autres tests s'y bloqueraient. Elle se lit sur l'ordre des verrous du geste.
 *
 * Décor : `BalanceFixtureTest`, et l'AMAP sans adhérent ni producteur (`seedAmapBlank()`).
 *
 * Lancement : dev/test package=amap file=ProducerTogether
 */
class ProducerTogetherTest extends BalanceFixtureTest {

	public function init(): void {

		parent::init();

		$this->seedAmapBlank();

	}

	/** Point 1. */
	public function testAnAcceptedInvitationTakesTheAmapBeforeCounting(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructureAmap = $this->getStructure($this->amapBlank);
		$eProducer = new Producer([
			'amap' => $eStructureAmap,
			'producer' => $this->getStructure($this->structureFirst),
			'user' => $this->getUser($this->userProducer)
		]);

		$this->assertEquals(0, $this->countProducers($eStructureAmap), 'décor : l\'AMAP a déjà un producteur');

		$this->assertAmapLockedFirst($eStructureAmap, fn() => $this->createProducer($eProducer, $eProducer['user']), 'l\'invitation acceptée');

		$this->assertEquals(1, $this->countProducers($eStructureAmap), 'témoin : le producteur n\'est pas entré');

	}

	/** Point 2. */
	public function testAReturnTakesTheAmapBeforeCounting(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		self::lockDecor();

		$this->connect(self::USER);

		[$eStructureAmap, $eContract] = $this->scene(3);

		$eProducer = $this->producer($eContract);

		// Sans build() : seul le statut compte, le retrait et ce qu'il défait sont ceux de `ProducerRetire`
		Producer::model()->update($eProducer, ['status' => Producer::ARCHIVED]);

		$this->assertEquals(0, $this->countProducers($eStructureAmap), 'décor : l\'AMAP garde un producteur');

		$this->assertAmapLockedFirst($eStructureAmap, fn() => ProducerLib::restore($this->producer($eContract)), 'le retour d\'un producteur');

		$this->assertEquals(1, $this->countProducers($eStructureAmap), 'témoin : le producteur n\'est pas revenu');

	}

	private function assertAmapLockedFirst(\structure\Structure $eStructureAmap, \Closure $gesture, string $message): void {

		$queries = $this->inStructure($eStructureAmap, fn() => \Database::capture($gesture));

		$lockAmap = $this->findLock($queries, $eStructureAmap);
		$lockProducers = $this->findLockOn($queries, Producer::model());

		$this->assertTrue($lockProducers !== NULL, 'témoin : '.$message.' ne compte pas les producteurs sous verrou');
		$this->assertTrue(($lockAmap !== NULL and $lockAmap < $lockProducers), $message.' compte les producteurs avant de verrouiller l\'AMAP');

	}

	private function countProducers(\structure\Structure $eStructureAmap): int {

		return Producer::model()
			->whereAmap($eStructureAmap)
			->whereStatus(Producer::ACTIVE)
			->count();

	}

}
