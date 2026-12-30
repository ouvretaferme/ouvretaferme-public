<?php
namespace plant;

class Plant extends PlantElement {

	public static function getSelection(): array {

		return parent::getSelection() + [
			'family' => ['name', 'fqn'],
		];

	}

	/**
	 * Le membre, et le visiteur d'une ferme école, qui en consulte la production. Le groupe qui observe la production
	 * d'une ferme n'ouvre pas ses espèces.
	 */
	public function canRead(): bool {

		$this->expects(['structure']);

		return (
			$this['structure']->canWrite() or
			$this['structure']->canSchool()
		);

	}

	/**
	 * Le membre seul : sans cette méthode, l'écriture retomberait sur `canRead()`, ouvert à la ferme école.
	 */
	public function canWrite(): bool {

		$this->expects(['structure']);

		return $this['structure']->canWrite();

	}

	/**
	 * La création ne retombe pas sur `canWrite()`, qui reste celui de `canRead()` : tout membre écrit
	 * le poids d'une caisse sur une espèce existante (`PlantCrateWeight`), mais seul qui gère la
	 * structure lui ajoute une espèce.
	 */
	public function canCreate(): bool {

		$this->expects(['structure']);

		return $this['structure']->canManage();

	}

	public function canUpdate(): bool {

		return (
			$this->isOwner() or
			$this['structure']->canManage()
		);

	}

	public function canDelete(): bool {

		$this->expects(['structure']);

		return $this['structure']->canManage();

	}

	/**
	 * Une copie du référentiel (`fqn` posé) ne naît qu'avec sa structure, et c'est par son `fqn`
	 * qu'elle reçoit ce que le référentiel partage (étiquettes, classement communautaire des
	 * critères) : la structure qui n'en veut plus la désactive.
	 */
	public function acceptDelete(): bool {

		$this->expects(['fqn']);

		return $this['fqn'] === NULL;

	}

	/**
	 * L'espèce se cultive-t-elle dans l'un de ces ateliers, nommés par leur fqn ? FALSE quand sa liste est à NULL, « pas
	 * traduite » : un lecteur qui parcourt des espèces le signale par `PlantLib::reportWithoutProductions()`.
	 */
	public function hasProduction(array $fqns): bool {

		$this->expects(['productions']);

		return \reference\ProductionLib::hasAny($this['productions'], $fqns);

	}

	/**
	 * L'espèce entre-t-elle dans le périmètre de la notation des variétés ?
	 *
	 * La campagne ne couvre que le légume : sur le reste (arbre fruitier, aromatique,
	 * engrais vert), les critères n'ont rien à décrire.
	 */
	public function acceptRating(): bool {

		return $this->hasProduction(PlantSetting::PRODUCTIONS_VEGETABLE);

	}

	/**
	 * Les fqn des ateliers végétaux (domaine `CROP` de `reference\Production`) que donnent les usages de l'espèce : ce qu'une
	 * écriture traduit dans `productions`, que les lecteurs lisent.
	 */
	public function getProductions(): array {

		$this->expects(['usageVegetable', 'usageFruit', 'usageSmallFruit', 'usageFlower', 'usageAromatic', 'usageMushroom', 'usageField']);

		return array_merge(
			$this['usageVegetable'] ? ['maraichage', 'legume'] : [],
			$this['usageFruit'] ? ['arboriculture', 'vigne'] : [],
			$this['usageSmallFruit'] ? ['petit-fruit'] : [],
			$this['usageFlower'] ? ['fleur', 'horticulture'] : [],
			$this['usageAromatic'] ? ['ppam'] : [],
			$this['usageMushroom'] ? ['champignon'] : [],
			$this['usageField'] ? ['grande-culture', 'semence'] : [],
		);

	}

	public function isOwner(): bool {

		$this->expects(['structure', 'fqn']);

		return (
			$this['structure']->canManage() and
			$this['fqn'] === NULL
		);

	}

	public static function properties(\PropertyList $l): void {

		// Le cast par défaut passe la valeur au `(float)` de PHP, qui lit « 6,5 » comme 6 et « 1e3 » comme 1000 avant tout contrôle : la valeur se lit ici, avant lui, et sans `Filter::check('float')`, qui refuserait « .5 » qu'un champ `number` poste.
		$l->property('crateWeight')
			->addBeforeCast('decimal', function(mixed &$crateWeight): bool {

				if($crateWeight === NULL or $crateWeight === '') {
					return TRUE;
				}

				if(is_string($crateWeight) === FALSE) {
					return FALSE;
				}

				$crateWeight = str_replace(',', '.', $crateWeight);

				return (preg_match('/^-?(\d+\.?\d*|\.\d+)$/', $crateWeight) === 1);

			})
			->addAfterCheck('missing', fn(?float $crateWeight): bool => $crateWeight !== NULL);

		$l->property('family')
			->replaceCheck(function(\reference\PlantFamily $ePlantFamily): bool {

				return (
					$ePlantFamily->empty() or
					\reference\PlantFamily::model()->exists($ePlantFamily)
				);

			});

		$l->property('criteria')
			->addAfterCast('tooMany', function(array &$criteria): bool {

				$criteria = array_values(array_unique(array_map(intval(...), (array)($criteria ?? []))));

				return (count($criteria) <= PlantSetting::PLANT_CRITERIA_MAX);

			})
			->addAfterCheck('known', function(array $criteria): bool {

				return \reference\PlantCriterion::model()
					->whereId('IN', $criteria)
					->count() === count($criteria);

			});

	}

}
?>
