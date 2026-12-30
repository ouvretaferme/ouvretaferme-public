<?php
namespace map;

class Bed extends BedElement {

	public static function getSelection(): array {
		return parent::getSelection() + [
			'zone' => ['seasonFirst', 'seasonLast', 'name'],
			'plot' => ['seasonFirst', 'seasonLast', 'name', 'zoneFill', 'zone', 'mode'],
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
	 * La planche reste dans le jardin où elle est enregistrée. Lu en base : l'élément porte déjà le jardin posté.
	 */
	private function isPlotStored(): bool {

		return Bed::model()
			->whereId($this)
			->wherePlot($this['plot'])
			->exists();

	}

	public static function properties(\PropertyList $l): void {

		$l->property('name')
			->addAfterCheck('empty', function(?string $name): bool {
				return ($name !== NULL);
			})
			->addAfterCheck('duplicate', function(string $name, \PropertyList $l): bool {

				// Sans jardin valide il n'y a pas de périmètre où chercher un doublon : sans ce
				// garde, expects() lèverait une exception au lieu de laisser parler l'échec du jardin
				$l->skipIfInvalid('plot');

				$this->expects(['plot']);

				if($this->offsetExists('id')) {
					Bed::model()->whereId('!=', $this);
				}

				return Bed::model()
					->wherePlot($this['plot'])
					->whereName($name)
					->whereStatus(Bed::ACTIVE)
					->exists() === FALSE;

			});

		$l->property('plot')
			->addAfterCheck('owned', function(Plot $ePlot, \PropertyList $l): bool {

				switch($l->for) {

					case 'create' :

						$this->expects(['structure']);

						if(
							Plot::model()
								->select(PlotElement::getSelection())
								->whereStructure($this['structure'])
								->get($ePlot) === FALSE
						) {
							return FALSE;
						}

						$this['zone'] = $ePlot['zone'];

						return TRUE;

					// En modification, la planche peut changer de parcelle : le jardin suit
					default :

						$this->expects(['structure']);

						// Les saisons de la parcelle servent à celles de la planche (étape `structure` de `seasonFirst` et `seasonLast`)
						if(
							Plot::model()
								->select(PlotElement::getSelection() + ['zone' => ['seasonFirst', 'seasonLast']])
								->whereStructure($this['structure'])
								->get($ePlot) === FALSE
						) {
							return FALSE;
						}

						$this['zone'] = $ePlot['zone'];

						return TRUE;

				}

			});

		$l->property('length')
			->replaceCheck(function(?float $length): bool {

				return (
					$length !== NULL and
					Bed::model()->check('length', $length)
				);

			});

		$l->property('width')
			->replaceCheck(function(?float $width): bool {

				return (
					$width !== NULL and
					Bed::model()->check('width', $width)
				);

			});

		foreach(['seasonFirst', 'seasonLast'] as $property) {
			$l->property($property)
				->addAfterCheck('plot', function(?int $season, \PropertyList $l) use($property): bool {

					$this->expects([
						'plot' => ['seasonFirst', 'seasonLast']
					]);

					// Une planche qui change de jardin suit les saisons du nouveau, même pour celle qu'elle porte déjà
					return (
						SeasonLib::acceptInParent($season, $this['plot']) or
						(SeasonLib::isStored($this, $property, $season, $l) and $this->isPlotStored())
					);

				});
		}

		$l->property('seasonLast')
			->addAfterCheck('consistency', function(?int $season, \PropertyList $l): bool {

				$l->skipIfInvalid('seasonFirst');

				return (
					$this['seasonFirst'] === NULL or
					$season === NULL or
					$this['seasonFirst'] <= $season or
					// Deux saisons à l'envers ne suivent pas la planche dans un autre jardin
					(SeasonLib::isIntervalStored($this, $season, $l) and $this->isPlotStored())
				);
			});

		foreach(['seasonFirst', 'seasonLast'] as $property) {
			$l->property($property)
				->addAfterCheck('structure', fn(?int $season, \PropertyList $l): bool => SeasonLib::acceptSeason($this, $property, $season, $l, $this['zone'], $this['plot']));
		}

	}

}
?>