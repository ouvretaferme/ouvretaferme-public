<?php
namespace main;

/**
 * L'encart de l'accueil connecté qui propose une AMAP : à qui il s'affiche (`PageLib::hasAmapLink()`).
 *
 * Lancement : dev/test package=main file=HomeAmap
 */
class HomeAmapTest extends \Test {

	public function testProducerWithoutAmap(): void {
		$this->assertEquals(\structure\StructureSetting::hasPresentationPackage(), $this->hasLink('roleProducer', [\structure\Structure::PRODUCER]));
	}

	/** Un groupe suffit à dire que le compte est installé. */
	public function testProducerWithoutFarm(): void {
		$this->assertEquals(\structure\StructureSetting::hasPresentationPackage(), $this->hasLink('roleProducer', [\structure\Structure::COMMUNITY]));
	}

	public function testCustomerNeverSeesIt(): void {
		$this->assertFalse($this->hasLink('roleCustomer', [\structure\Structure::PRODUCER]));
	}

	public function testAccountWithoutStructure(): void {
		$this->assertFalse($this->hasLink('roleProducer', []));
	}

	public function testDuringTheCreationOfAStructure(): void {
		$this->assertFalse($this->hasLink('roleProducer', [\structure\Structure::PRODUCER], isStructureCreate: TRUE));
	}

	public function testAccountWithAnAmap(): void {
		$this->assertFalse($this->hasLink('roleProducer', [\structure\Structure::PRODUCER, \structure\Structure::AMAP]));
	}

	public function testFarmThatDeliversAnAmap(): void {
		$this->assertEquals(\structure\StructureSetting::hasPresentationPackage(), $this->hasLink('roleProducer', [\structure\Structure::PRODUCER], hasAmap: TRUE));
	}

	/** Sans le site de présentation, qui le dessine, l'encart est vide. */
	public function testBannerLeadsToTheCreation(): void {

		$link = new HomeUi()->getAmapLink();

		if(\structure\StructureSetting::hasPresentationPackage()) {
			$this->assertTrue(str_contains($link, 'href="/demarrer/amap"'));
		} else {
			$this->assertEquals('', $link);
		}

	}

	/**
	 * `$hasAmap` dit si la ferme livre une AMAP : la colonne qu'écrit `amap\ProducerLib` est posée sur la configuration
	 * partagée de la ferme du décor, et rendue ensuite.
	 */
	private function hasLink(string $role, array $types, bool $isStructureCreate = FALSE, bool $hasAmap = FALSE): bool {

		$eUser = new \user\User([
			'id' => 1,
			'roleProducer' => ($role === 'roleProducer'),
			'roleCustomer' => ($role === 'roleCustomer'),
			'roleConsultant' => FALSE,
			'roleTeacher' => FALSE,
		]);

		$ccStructure = new \Collection();
		$ccStructure->setDepth(2);

		foreach($types as $type) {
			$ccStructure[$type] = new \Collection([
				\structure\FixtureLib::F1 => new \structure\Structure(['id' => \structure\FixtureLib::F1, 'type' => $type]),
			]);
		}

		$eFeature = new \structure\Structure(['id' => \structure\FixtureLib::F1])->conf(\structure\Feature::class);
		$hasAmapInitial = $eFeature['hasAmap'];

		try {

			$eFeature['hasAmap'] = $hasAmap;

			return PageLib::hasAmapLink($eUser, $ccStructure, $isStructureCreate);

		} finally {
			$eFeature['hasAmap'] = $hasAmapInitial;
		}

	}

}
?>
