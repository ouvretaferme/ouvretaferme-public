<?php
namespace map;

class Zone extends ZoneElement {

	public static function getSelection(): array {

		return parent::getSelection() + [
			'structure' => \structure\StructureElement::getSelection(),
		];

	}

	public function getArea(): string {

		if($this['area'] > 1000) {
			$area = s("{value} ha", \util\TextUi::number($this['area'] / 10000, 2));
		} else {
			$area = s("{value} m²", $this['area']);
		}

		return $area;

	}

	public function canRead(): bool {

		$this->expects(['structure']);
		return $this['structure']->canRead();

	}

	public function canWrite(): bool {

		$this->expects(['structure']);
		return $this['structure']->canManage();

	}

	public static function properties(\PropertyList $l): void {

		$l->property('use')
			->addAfterCheck('empty', function(?string $use): bool {

				return ($use !== NULL);

			});

		$l->property('area')
			// Un contour posté donne sa surface : celle qu'envoie le navigateur n'est qu'un affichage, et un client de l'API
			// n'a pas à pouvoir en enregistrer une autre. Les listes construisent donc le contour avant la surface.
			->addAfterCast('drawn', function(&$area, \PropertyList $l): bool {

				$l->skipIfInvalid('coordinates');

				if($l->isBuilt('coordinates') and $this['coordinates'] !== NULL) {
					$area = MapLib::getArea($this['coordinates']);
				}

				return TRUE;

			})
			// Mesuré autrement depuis l'enregistrement, le même contour donnerait une autre surface
			->keepStored(['drawn'], ['coordinates'])
			->refuseReplaced();

		$l->property('coordinates')
			// Le schéma ne juge que des points : un contour de deux sommets passerait jusqu'à la base, qui
			// répondrait par une erreur SQL. L'absence de contour reste une valeur, celle d'une parcelle pas
			// encore tracée, sauf sur la route du tracé, qui n'existe que pour en poser un.
			->addAfterCheck('ring', function(?array &$coordinates, \PropertyList $l): bool {

				if($coordinates === NULL) {
					return ($l->for !== 'shape');
				}

				$coordinates = MapLib::castPoints($coordinates);

				return MapLib::isRing($coordinates);

			});

		foreach(['seasonFirst', 'seasonLast'] as $property) {
			$l->property($property)
				->addAfterCheck('structure', fn(?int $season, \PropertyList $l): bool => SeasonLib::acceptSeason($this, $property, $season, $l));
		}

		$l->property('seasonLast')
			->addAfterCheck('consistency', function(?int $season, \PropertyList $l): bool {

				$l->skipIfInvalid('seasonFirst');

				return (
					$this['seasonFirst'] === NULL or
					$season === NULL or
					$this['seasonFirst'] <= $season
				);
			});

		// Les saisons de la parcelle bornent ses jardins et ses planches (ZoneLib::update()) : celui qui finit avant son début, ou
		// commence après sa fin, ne serait plus exploité aucune saison et quitterait tous les plans. Le refus le nomme : il passe par
		// une exception, une étape qui rend FALSE ne portant au message que la parcelle et la saison postée. Une parcelle créée n'a
		// encore ni l'un ni l'autre
		foreach(['seasonFirst', 'seasonLast'] as $property) {
			$l->property($property)
				->addAfterCheck('plot', function(?int $season, \PropertyList $l) use($property): bool {

					if($season === NULL or $l->for === 'create' or SeasonLib::isStored($this, $property, $season, $l)) {
						return TRUE;
					}

					$ePlot = PlotLib::getOutside($this, $property, $season);

					if($ePlot->notEmpty()) {
						throw new \FailException('map\Zone::'.$property.'.plot', ['ePlot' => $ePlot]);
					}

					return TRUE;

				})
				// Une planche posée à même la parcelle, ou dont les saisons sont plus courtes que celles de son jardin
				->addAfterCheck('bed', function(?int $season, \PropertyList $l) use($property): bool {

					if($season === NULL or $l->for === 'create' or SeasonLib::isStored($this, $property, $season, $l)) {
						return TRUE;
					}

					$eBed = BedLib::getOutside($this, $property, $season);

					if($eBed->notEmpty()) {
						throw new \FailException('map\Zone::'.$property.'.bed', ['eBed' => $eBed]);
					}

					return TRUE;

				});
		}

	}

}
?>