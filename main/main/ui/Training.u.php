<?php
namespace main;

/**
 * Ce que la page des formations et l'accueil des producteurs affichent pareil d'une date : ses jours,
 * ses heures et le lien d'inscription.
 */
class TrainingUi {

	/**
	 * L'inscription se prend chez l'organisme quand la date ou sa formation en donne l'adresse : la
	 * page publique du réseau n'y ajouterait qu'un clic de plus vers le même formulaire. Sinon,
	 * l'inscription se fait sur la page publique de la date.
	 */
	public static function getEnroll(\structure\Community $eCommunity, \learning\Date $eDate, string $class): string {
		return self::getEnrollLink($eCommunity, $eDate, $class, self::isWaiting($eDate) ? s("S'inscrire en liste d'attente") : s("S'inscrire"));
	}

	/**
	 * Le même lien, au nom de la formation, pour un rang de date qui dit déjà la date et l'heure.
	 */
	public static function getEnrollNamed(\structure\Community $eCommunity, \learning\Date $eDate): string {
		return self::getEnrollLink($eCommunity, $eDate, '', encode($eDate['course']['name']));
	}

	// La liste d'attente se tient sur la page publique de la date : un formulaire de l'organisme n'en dit rien.
	private static function isWaiting(\learning\Date $eDate): bool {
		return (
			$eDate->getExternalUrl() === NULL and
			$eDate->isWaitingForNew()
		);
	}

	private static function getEnrollLink(\structure\Community $eCommunity, \learning\Date $eDate, string $class, string $label): string {

		$url = $eDate->getExternalUrl();
		$attribute = ($class === '') ? '' : ' class="'.$class.'"';

		if($url !== NULL) {
			return '<a href="'.encode($url).'" target="_blank"'.$attribute.'>'.$label.'</a>';
		}

		return '<a href="'.\learning\DatePublicUi::urlDate($eCommunity, $eDate).'"'.$attribute.'>'.$label.'</a>';

	}

	public static function getDateSchedule(\learning\Date $eDate): string {

		$hours = self::getDayHours($eDate);

		if($hours === NULL) {
			return self::getDays($eDate);
		}

		return s("{day}, {hours}", ['day' => self::getDays($eDate), 'hours' => $hours]);

	}

	/**
	 * Les jours d'une date, à côté du calendrier qui n'en montre que le premier, dont le quantième ne
	 * se répète donc pas : « Lundi », « Lundi et mardi » ou « Du lundi au jeudi » quand ils se suivent.
	 * Des jours espacés portent le leur, que rien d'autre ne dit : « Lundi, puis lundi 15 », et leur
	 * mois quand ce n'est plus celui du calendrier : « Lundi, puis lundi 12 avril ».
	 */
	public static function getDays(\learning\Date $eDate): string {

		$days = $eDate->getDays();

		$from = \learning\DateUi::getDayName($days[0]);

		if(count($days) === 1) {
			return $from;
		}

		if($eDate->isConsecutive()) {

			$to = mb_strtolower(\learning\DateUi::getDayName($days[count($days) - 1]));

			return match(count($days)) {
				2 => s("{from} et {to}", ['from' => $from, 'to' => $to]),
				default => s("Du {from} au {to}", ['from' => mb_strtolower($from), 'to' => $to]),
			};

		}

		$others = array_map(fn(string $day): string => mb_strtolower((substr($day, 0, 7) === substr($days[0], 0, 7)) ?
			\learning\DateUi::getShortDay($day) :
			\learning\DateUi::getDayName($day).' '.\util\DateUi::textual($day, \util\DateUi::DAY_MONTH)
		), array_slice($days, 1));
		$last = array_pop($others);

		return s("{from}, puis {to}", [
			'from' => $from,
			'to' => ($others === []) ? $last : s("{list} et {last}", ['list' => implode(', ', $others), 'last' => $last])
		]);

	}

	/**
	 * Les heures d'une date, quand elles sont les mêmes chaque jour (`Date::getDayHours()`). NULL
	 * sinon : la page de la date les dit jour par jour.
	 */
	public static function getDayHours(\learning\Date $eDate): ?string {

		$hours = $eDate->getDayHours();

		return ($hours === NULL) ? NULL : self::getHours($hours['start'], $hours['end']);

	}

	public static function getHours(string $start, string $end): string {
		return s("{start} à {end}", [
			'start' => str_replace([':00', ':'], 'h', $start),
			'end' => str_replace([':00', ':'], 'h', $end),
		]);
	}

}
?>
