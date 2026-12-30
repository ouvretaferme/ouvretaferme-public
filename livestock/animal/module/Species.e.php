<?php
namespace animal;

class Species extends SpeciesElement {

	public static function getSelection(): array {

		return parent::getSelection() + [
			'production' => ['fqn', 'name'],
		];

	}

	public function canRead(): bool {

		$this->expects(['structure']);

		return $this['structure']->canWrite();

	}

	public function canWrite(): bool {

		$this->expects(['structure']);

		return $this['structure']->canManage();

	}

	/**
	 * Une copie du référentiel (`fqn` posé) se désactive sans se supprimer, comme une espèce cultivée
	 * (`plant\Plant::acceptDelete()`) ; une espèce privée ne se supprime qu'une fois ses races retirées. `breeds`
	 * est le compte que `SpeciesLib::getByStructure()` et `SpeciesLib::delete()` posent.
	 */
	public function acceptDelete(): bool {

		$this->expects(['fqn', 'breeds']);

		return (
			$this['fqn'] === NULL and
			$this['breeds'] === 0
		);

	}

	public function isOwner(): bool {

		$this->expects(['fqn']);

		return $this['fqn'] === NULL;

	}

	public static function properties(\PropertyList $l): void {

		$l->property('production')
			->replaceCheck(function(\reference\Production $eProduction): bool {

				if($eProduction->empty()) {
					return TRUE;
				}

				// Un atelier d'élevage du référentiel : le lien ne désigne jamais une culture ni un artisanat.
				return SpeciesLib::getProductions()->contains(fn(\reference\Production $e) => $e->is($eProduction));

			});

	}

}
?>
