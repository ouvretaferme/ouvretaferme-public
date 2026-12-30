<?php
namespace map;

class SeasonUi {

	public function getDescriberField(\util\FormUi $form, \Element $e, \structure\Structure $eStructure, ?Zone $eZone, ?Plot $ePlot, string $property, string $placeholder) {

		$attributes = [
			'placeholder' => $placeholder
		];

		if($property === 'seasonLast') {
			$attributes['default'] = NULL;
		} else {
			$attributes['default'] = \Clock::year();
		}

		$values = [];

		[$first, $last] = $eStructure->conf(Configuration::class)->getSeasonsOffered($eZone ?? new Zone(), $ePlot ?? new Plot());

		$getLabel = fn(int $season) => ($property === 'seasonFirst') ? s("la saison {value}", $season) : s("la fin de saison {value}", $season);

		for($season = $first; $season <= $last; $season++) {
			$values[$season] = $getLabel($season);
		}

		$seasonStored = $e[$property] ?? NULL;

		// Une saison enregistrée hors de celles-ci reste au menu : sans elle, le champ part vide et un simple renommage l'efface
		if($seasonStored !== NULL and isset($values[$seasonStored]) === FALSE) {
			$values[$seasonStored] = $getLabel($seasonStored);
			ksort($values);
		}

		// Une saison qui diffère d'une planche à l'autre, dans la modification de plusieurs planches, reste celle de chacune
		if(in_array($property, $e['propertiesMixed'] ?? [])) {
			$values = [BedLib::SEASON_MIXED => s("Plusieurs valeurs")] + $values;
			$seasonStored = BedLib::SEASON_MIXED;
		}

		return $form->select($property, $values, $seasonStored, $attributes);

	}

	public function getField(\util\FormUi $form, \Element $e, string $label): string {

		return $form->layout($e, [
			['fields' => [\util\FormUi::row(['seasonFirst', 'seasonLast'], $label, columns: 2)]]
		], [
			'seasonFirst' => fn($d) => $d->label = s("Depuis"),
			'seasonLast' => fn($d) => $d->label = s("Jusqu'à"),
		]);

	}

	public static function getInterval(Bed|Plot|Zone $e): string {

		$e->expects(['seasonFirst', 'seasonLast']);

		if($e['seasonFirst'] !== NULL and $e['seasonLast'] !== NULL) {
			if($e['seasonFirst'] === $e['seasonLast']) {
				return $e['seasonLast'];
			} else {
				return $e['seasonFirst'].' - '.$e['seasonLast'];
			}
		} else if($e['seasonFirst'] !== NULL) {
			return s("Depuis {value}", $e['seasonFirst']);
		} else if($e['seasonLast'] !== NULL) {
			return s("Jusqu'en {value}", $e['seasonLast']);
		} else {
			return '';
		}

	}

}
?>
