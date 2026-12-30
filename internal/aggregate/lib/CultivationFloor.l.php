<?php
namespace aggregate;

/**
 * Les planchers d'anonymat que la bibliothèque de cultures applique à la lecture, et la population qu'elle lit.
 *
 * Deux jeux seulement. Celui du parc, les seuils de CultivationSetting sur toutes les fermes de l'agrégat, que lit
 * toute page par défaut. Celui d'un réseau, que lit l'équipe du réseau sur l'onglet Bibliothèque (décidé le
 * 2026-12-16) : les planchers d'anonymat y tombent à une ferme, parce que l'onglet Cultures montre déjà à cette
 * équipe le plan de chaque ferme, nommée, et que la lecture se borne aux fermes qui le lui partagent.
 *
 * Les deux vont ensemble et ne se séparent pas : un plancher levé ne se construit que par withNetwork(), qui
 * exige la population et borne à elle chaque lecture de l'agrégat (CultivationLib::getByPlant(),
 * CultivationVarietyLib::getByPlant(), CultivationMonthLib::compute()). Ce qui n'est pas un plancher d'anonymat
 * reste dans CultivationSetting et vaut pour les deux : le seuil de séries d'une ferme (une qualité de la donnée),
 * le nombre de variétés d'un créneau, la part sous abri tue, le nombre de conduites montrées et les seuils de
 * calcul d'une médiane ou d'une saison.
 *
 * Le jeu courant vit le temps d'un appel, comme la pause de `\pdp\CurlLib::withPause()` : withNetwork() l'arme et
 * le retire en sortant, exception comprise, si bien qu'aucune lecture hors de l'appel ne le voit.
 */
class CultivationFloorLib {

	private static ?CultivationFloorLib $current = NULL;

	/**
	 * @param ?int[] $structures Les fermes lues, NULL pour tout le parc.
	 */
	private function __construct(
		public readonly ?array $structures,
		public readonly int $slotStructures,
		public readonly int $slotStructuresShare,
		public readonly int $slotVarietyStructures,
		public readonly int $cohortStructures,
		public readonly int $varietyStructures,
		public readonly int $varietyMonthStructures,
		public readonly int $varietyWeekStructures,
		public readonly int $conductStructures,
	) {
	}

	/**
	 * Le jeu que lit l'appel en cours : celui d'un réseau dans withNetwork(), celui du parc partout ailleurs.
	 */
	public static function get(): CultivationFloorLib {

		return self::$current ?? self::getPark();

	}

	public function isLifted(): bool {

		return ($this->structures !== NULL);

	}

	private static function getPark(): CultivationFloorLib {

		return new CultivationFloorLib(
			structures: NULL,
			slotStructures: CultivationSetting::SLOT_STRUCTURES_MIN,
			slotStructuresShare: CultivationSetting::SLOT_STRUCTURES_SHARE_MIN,
			slotVarietyStructures: CultivationSetting::SLOT_VARIETY_STRUCTURES_MIN,
			cohortStructures: CultivationSetting::COHORT_STRUCTURES_MIN,
			varietyStructures: CultivationSetting::VARIETY_STRUCTURES_MIN,
			varietyMonthStructures: CultivationSetting::VARIETY_MONTH_STRUCTURES_MIN,
			varietyWeekStructures: CultivationSetting::VARIETY_WEEK_STRUCTURES_MIN,
			conductStructures: CultivationSetting::CONDUCT_STRUCTURES_MIN,
		);

	}

	/**
	 * Lit l'agrégat sur les seules fermes de `$structures`, planchers levés, le temps de `$callback`.
	 *
	 * Une population vide est refusée et non lue comme « aucune borne » : la lecture retomberait sur le parc entier
	 * sans plancher. L'appelant qui n'a aucune ferme à lire ne lit rien. Un appel dans un autre est refusé aussi :
	 * il n'y a qu'une population à la fois, et la seconde ne doit pas survivre à la sortie de la première.
	 *
	 * @param int[] $structures
	 */
	public static function withNetwork(array $structures, \Closure $callback): mixed {

		if($structures === []) {
			throw new \Exception('Floor lifted without population');
		}

		if(self::$current !== NULL) {
			throw new \Exception('Floor already lifted');
		}

		$structures = array_values(array_unique(array_map(intval(...), $structures)));
		sort($structures);

		self::$current = new CultivationFloorLib(
			structures: $structures,
			slotStructures: 1,
			slotStructuresShare: 0,
			slotVarietyStructures: 1,
			cohortStructures: 1,
			varietyStructures: 1,
			varietyMonthStructures: 1,
			varietyWeekStructures: 1,
			conductStructures: 1,
		);

		try {
			return $callback();
		} finally {
			self::$current = NULL;
		}

	}

}
?>
