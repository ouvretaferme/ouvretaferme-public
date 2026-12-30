<?php
namespace learning;

/**
 * Une case signée de la feuille d'émargement électronique d'une date : une personne, un jour, une
 * demi-journée (`DateSignatureLib::getSlots()`), ou la contresignature de l'encadrement, sans
 * personne ni demi-journée, posée à la clôture. Une signature ne se modifie ni ne s'efface : seule la
 * passe qui anonymise les inscriptions la retire, avec la date (`DateSignatureLib::purgeAnonymized()`).
 * Elle se lit comme la liste des inscrits de sa date, par son encadrement.
 */
class DateSignature extends DateSignatureElement {

	/**
	 * Au-delà, ce n'est plus une signature tracée au doigt : la zone en garde au plus quelques
	 * centaines de points.
	 */
	const STROKES_MAX = 20000;

	/**
	 * Une case de la feuille se nomme par son jour et sa demi-journée (`DateSignatureLib::getSlots()`).
	 */
	public static function getSlotKey(string $day, string $half): string {
		return $day.'-'.$half;
	}

	public static function isStarted(array $slot): bool {
		return ($slot['startAt'] <= \Clock::datetime());
	}

	public static function isEnded(array $slot): bool {
		return ($slot['endAt'] < \Clock::datetime());
	}

	public static function isOpen(array $slot): bool {
		return (self::isStarted($slot) and self::isEnded($slot) === FALSE);
	}

	public function canRead(): bool {

		$this->expects(['date']);

		return $this['date']->canRun();

	}

	public function isTyped(): bool {

		$this->expects(['strokes']);

		return ($this['strokes'] === NULL);

	}

	public function isCountersignature(): bool {

		$this->expects(['dateEnrollment']);

		return $this['dateEnrollment']->empty();

	}

	public static function properties(\PropertyList $l): void {

		// Seule la signature sur l'appareil de l'encadrement construit la raison, qu'elle exige.
		$l->property('reason')
			->addAfterCheck('empty', fn(?string $reason): bool => ($reason !== NULL));

		// Une suite de traits, chacun une suite de points « x,y » en millièmes de la zone, séparés par
		// des espaces, les traits par des points-virgules : ni balise ni attribut ne peut s'y glisser
		// avant d'être rendus en SVG (`DateSignatureUi::getSvg()`).
		$l->property('strokes')
			->addAfterCheck('format', fn(?string $strokes): bool => (
				$strokes === NULL or (
					strlen($strokes) <= DateSignature::STROKES_MAX and
					preg_match('/^[0-9]{1,4},[0-9]{1,4}( [0-9]{1,4},[0-9]{1,4})*(;[0-9]{1,4},[0-9]{1,4}( [0-9]{1,4},[0-9]{1,4})*)*$/', $strokes) === 1
				)
			));

	}

}
?>
