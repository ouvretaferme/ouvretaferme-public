<?php
namespace map;

class SeasonLib {

	public static function getOnline($season): int {

		$season = (int)$season;

		if($season < \Clock::year() - 100 or $season > \Clock::year() + 100) {
			throw new \NotExpectedAction('Invalid season');
		}

		self::setOnline($season);

		return $season;

	}

	public static function setOnline($season): void {

		\main\MainSetting::$onlineSeason = $season;

	}

	public static function whereSeason(\ModuleModel $m, ?int $season): \ModuleModel {

		if($season !== NULL) {
			$m
				->where('seasonFirst IS NULL OR seasonFirst <= '.$season)
				->where('seasonLast IS NULL OR seasonLast >= '.$season);
		}

		return $m;

	}

	/**
	 * Restreint `$m` aux jardins ou aux planches que la première ou la dernière saison d'une parcelle ou d'un jardin laisserait sans
	 * aucune saison : ceux qui finissent avant son début, ou qui commencent après sa fin. Le plus éloigné vient en tête, sa saison
	 * les garde tous. `$seasonFirstStored` est le début qui les borne déjà, vide pour une planche qui change de jardin.
	 */
	public static function whereOutside(\ModuleModel $m, string $property, int $season, ?int $seasonFirstStored): \ModuleModel {

		// Des saisons déjà à l'envers les tiennent hors de tous les plans : la saison postée ne leur retire rien, et aucun écran ne les montre
		$m->where('seasonFirst IS NULL OR seasonLast IS NULL OR seasonLast >= seasonFirst');

		return match($property) {

			// De même pour ceux qui finissent avant le début que le parent porte déjà
			'seasonFirst' => $m
				->where('seasonLast', '<', $season)
				->where('seasonLast', '>=', $seasonFirstStored, if: $seasonFirstStored !== NULL)
				->sort(['seasonLast' => SORT_ASC, 'name' => SORT_ASC]),

			'seasonLast' => $m
				->where('seasonFirst', '>', $season)
				->sort(['seasonFirst' => SORT_DESC, 'name' => SORT_ASC])

		};

	}

	/**
	 * Restreint `$m` aux jardins ou aux planches qui prennent la fin de leur parcelle ou de leur jardin quand elle passe de
	 * `$seasonLastStored` à `$seasonLast` : ceux qui iraient au-delà de la nouvelle, et ceux qui finissaient avec lui. Un enfant sans
	 * fin reçoit celle de son parent, donc rien ne le distingue de celui qui a été fini à la main la même saison.
	 */
	public static function whereFollowing(\ModuleModel $m, ?int $seasonLastStored, ?int $seasonLast): \ModuleModel {

		if($seasonLast === NULL) {
			return $m->where('seasonLast = '.$seasonLastStored);
		}

		return $m->where('seasonLast IS NULL OR seasonLast > '.$seasonLast.($seasonLastStored === NULL ? '' : ' OR seasonLast = '.$seasonLastStored));

	}

	/**
	 * La première ou la dernière saison postée pour une parcelle, un jardin ou une planche est vide, ouverte dans la structure, ou
	 * parmi celles que propose le formulaire. Celle que l'élément porte déjà passe même si la structure l'a retirée depuis.
	 */
	public static function acceptSeason(\Element $eElement, string $property, ?int $season, \PropertyList $l, Zone $eZone = new Zone(), Plot $ePlot = new Plot()): bool {

		if($season === NULL) {
			return TRUE;
		}

		$eElement->expects(['structure']);

		$eConfiguration = $eElement['structure']->conf(Configuration::class);

		[$first, $last] = $eConfiguration->getSeasonsOffered($eZone, $ePlot);

		return (
			$eConfiguration->checkSeason($season) or
			($season >= $first and $season <= $last) or
			self::isStored($eElement, $property, $season, $l)
		);

	}

	/**
	 * La saison postée pour un jardin ou une planche est vide ou tombe pendant l'exploitation de sa parcelle ou de son jardin. Un
	 * début après la fin du parent, ou une fin avant son début, ne laisserait aucune saison à l'élément.
	 */
	public static function acceptInParent(?int $season, \Element $eElementParent): bool {

		return (
			$season === NULL or
			(
				($eElementParent['seasonFirst'] === NULL or $season >= $eElementParent['seasonFirst']) and
				($eElementParent['seasonLast'] === NULL or $season <= $eElementParent['seasonLast'])
			)
		);

	}

	/**
	 * En modification, la saison postée est celle que l'élément porte déjà, qui passe alors même hors des bornes : un client de
	 * l'API renvoie ce qu'il a lu, et une planche a pu garder une fin d'avant son jardin.
	 */
	public static function isStored(\Element $eElement, string $property, ?int $season, \PropertyList $l): bool {
		return ($l->for === 'update' and $season === $eElement[$property]);
	}

	/**
	 * En modification, les deux saisons sont celles que l'élément porte déjà : une planche déplacée dans un jardin fini avant qu'elle
	 * commence, sans que BedLib::acceptPlot() la refuse, en a pris la fin, et se renvoie avec ses deux saisons à l'envers. La
	 * première se lit en base, l'élément portant déjà celle qui est postée.
	 */
	public static function isIntervalStored(\Element $eElement, ?int $seasonLast, \PropertyList $l): bool {

		return (
			self::isStored($eElement, 'seasonLast', $seasonLast, $l) and
			$eElement::model()
				->whereId($eElement)
				->whereSeasonFirst($eElement['seasonFirst'])
				->exists()
		);

	}

	/**
	 * Les saisons d'une planche ou d'un jardin, bornées par celles de son parent : une fin vide ou plus tardive prend celle du
	 * parent quand il en a une, un début plus précoce prend le sien. Une fin vide se lit « jusqu'à la disparition du parent »,
	 * mais whereSeason() ne compare que les colonnes de l'élément, qui portent donc elles-mêmes la fin du parent. Rend les
	 * valeurs à écrire, et les pose sur l'élément.
	 */
	public static function bound(\Element $eElement, \Element $eElementParent): array {

		$values = [];

		// Une saison que l'élément ne porte pas n'est pas écrite : ce n'est pas une saison vide
		if(
			$eElement->offsetExists('seasonLast') and
			$eElementParent['seasonLast'] !== NULL and
			($eElement['seasonLast'] === NULL or $eElement['seasonLast'] > $eElementParent['seasonLast'])
		) {
			$values['seasonLast'] = $eElementParent['seasonLast'];
		}

		if(
			$eElement->offsetExists('seasonFirst') and
			$eElementParent['seasonFirst'] !== NULL and
			$eElement['seasonFirst'] !== NULL and
			$eElement['seasonFirst'] < $eElementParent['seasonFirst']
		) {
			$values['seasonFirst'] = $eElementParent['seasonFirst'];
		}

		foreach($values as $property => $value) {
			$eElement[$property] = $value;
		}

		return $values;

	}

}
?>
