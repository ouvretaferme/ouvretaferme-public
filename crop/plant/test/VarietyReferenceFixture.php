<?php
namespace plant;

/**
 * Le décor des tests qui rattachent des variétés de structure au référentiel ou qui en réunissent les fiches : une espèce de
 * la structure reliée à celle du référentiel, des fiches et leurs graphies, des variétés saisies et notées, et la lecture de
 * ce qu'une variété et son vote citent.
 *
 * Un trait pour un test qui hérite de `PlantFixtureTest`, hors d'un `.t.php`, à charger par `require_once`.
 */
trait VarietyReferenceFixture {

	/** L'espèce de la structure, copie de celle du référentiel, qui a un code du ministère. */
	protected function getPlantLinked(): Plant {

		return $this->once('plantLinked', function() {

			$ePlantGlobal = $this->getPlantGlobal();
			$ePlantGlobal['oepp'] = 66002;

			\reference\PlantLib::update($ePlantGlobal, ['oepp']);

			$ePlant = $this->createPlant();
			$ePlant['fqn'] = $ePlantGlobal['fqn'];
			$ePlant['reference'] = $ePlantGlobal;

			// Hors de build() : le fqn et la référence viennent du référentiel, aucun formulaire ne les pose
			PlantLib::update($ePlant, ['fqn', 'reference']);

			return $ePlant;

		});

	}

	/** Une autre espèce de la structure pour la même espèce du référentiel : elle y renvoie, sans en porter le fqn. */
	protected function getPlantSecond(): Plant {

		return $this->once('plantSecond', function() {

			$ePlant = $this->createPlant();
			$ePlant['reference'] = $this->getPlantGlobal();

			// Hors de build() : la référence vient du référentiel, aucun formulaire ne la pose
			PlantLib::update($ePlant, ['reference']);

			return $ePlant;

		});

	}

	/** Une variété du référentiel et ses graphies. */
	protected function createReference(array $names, ?int $oepp = NULL): \reference\PlantVariety {

		$this->getPlantLinked();

		$ePlantVariety = $this->createVarietyGlobal();
		$ePlantVariety['oepp'] = $oepp;

		\reference\PlantVarietyLib::update($ePlantVariety, ['oepp']);

		foreach($names as $name) {

			// Hors de build() : les graphies viennent du journal, aucun formulaire ne les pose
			\reference\PlantVarietyNameLib::create(new \reference\PlantVarietyName([
				'variety' => $ePlantVariety,
				'plant' => $this->getPlantGlobal(),
				'name' => $name,
				'searchKey' => \reference\PlantVarietyNameLib::getSearchKey($name),
				'sortKey' => \reference\PlantVarietyNameLib::getSortKey($name),
			]));

		}

		return $ePlantVariety;

	}

	protected function enter(string $name, ?int $oepp = NULL, Plant $ePlant = new Plant()): Variety {

		// Hors de build() : le décor veut ces valeurs exactement, code du ministère compris
		$eVariety = new Variety([
			'name' => $name,
			'structure' => $this->eStructure,
			'plant' => $ePlant->notEmpty() ? $ePlant : $this->getPlantLinked(),
			'oepp' => $oepp,
			'supplierSeed' => new \work\Supplier(),
			'supplierPlant' => new \work\Supplier(),
		]);

		VarietyLib::create($eVariety);

		return $eVariety;

	}

	protected function rate(Variety $eVariety, int $overall): void {

		$eVariety['ratingOverall'] = $overall;

		VarietyLib::update($eVariety, ['ratingOverall']);
		VarietyLib::updateRatingStatus($eVariety, Variety::RATED);

	}

	/** La référence et le fqn de la variété, relus en base. */
	protected function assertLinked(\reference\PlantVariety $ePlantVariety, Variety $eVariety, string $message): void {

		$eVarietyRead = Variety::model()
			->select(['id', 'fqn', 'reference'])
			->whereStructure($this->eStructure)
			->whereId($eVariety)
			->get();

		$this->assertTrue($eVarietyRead->notEmpty(), 'la variété est en base');
		$this->assertEquals(
			$ePlantVariety->empty() ? [NULL, NULL] : [$ePlantVariety['id'], $ePlantVariety['fqn']],
			[$eVarietyRead['reference']['id'] ?? NULL, $eVarietyRead['fqn']],
			$message
		);

	}

	protected function assertVote(\reference\PlantVariety $ePlantVariety, int $overall, Variety $eVariety, string $message): void {

		$eVarietyRating = \aggregate\VarietyRating::model()
			->select(['reference', 'overall'])
			->whereStructure($this->eStructure)
			->whereVariety($eVariety)
			->get();

		$this->assertTrue($eVarietyRating->notEmpty(), 'le vote est en base');
		$this->assertEquals([$ePlantVariety['id'] ?? NULL, $overall], [$eVarietyRating['reference']['id'] ?? NULL, $eVarietyRating['overall']], $message);

	}

}
?>