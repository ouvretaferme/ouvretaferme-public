<?php
namespace plant;

/**
 * La bibliothèque de cultures vue par l'équipe d'un réseau (décidé le 2026-12-16) : les mêmes écrans que ceux
 * d'une ferme, calculés sur les seules fermes du réseau qui lui partagent leur production, sans plancher
 * d'anonymat. L'onglet Cultures montre déjà à cette équipe le plan de chacune, nommée : la bibliothèque n'en dit
 * pas plus, elle le range par espèce.
 *
 * La population se calcule ici et nulle part ailleurs, et l'agrégat ne se lit qu'à travers elle
 * (`\aggregate\CultivationFloorLib::withNetwork()`), qui borne chaque lecture à ces fermes.
 */
class CommunityNetworkLib {

	/**
	 * La portée que l'adresse demande (décidé le 2026-12-17) : sans rien, toute la bibliothèque, celle de
	 * `/communaute/bibliotheque`, sur tout le parc et sous ses planchers d'anonymat ; `reseau=1`, un sous-groupe validé ou
	 * un département demandé, les seules fermes du réseau. Un département que la population ne porte pas reste une demande
	 * sur le réseau : il ne filtre rien (`getPopulation()`), et la page montre tout le réseau.
	 */
	public static function isNetworkScope(?int $network, \structure\Section $eSection, ?string $department): bool {

		return (
			$network === 1 or
			$eSection->notEmpty() or
			$department !== NULL
		);

	}

	/**
	 * Les fermes que l'onglet lit, et ce que le champ Périmètre propose (`CommunityUi::getNetworkScope()`).
	 *
	 * `$cStructure` est la liste de l'écran, déjà bornée par `CommunityAction::prepareSection()` au sous-groupe
	 * regardé et à la portée du lecteur. `$cStructureCommunity` est celle du réseau entier, dont le champ compte
	 * les sous-groupes et les départements : un lecteur borné à des sous-groupes n'en a pas d'autre que la sienne.
	 * Une ferme entre si elle partage sa production avec le lecteur (`findSharing()`, la population de
	 * l'onglet Cultures) et consent à l'agrégat, consentement lu ici et non dans l'agrégat, qui ne voit un retrait
	 * qu'à la projection de la nuit. Le département vient de l'adresse : il ne vaut que s'il porte une ferme de
	 * cette population, sinon il ne filtre rien. `structuresSharing` compte les fermes de `$cStructure` qui partagent,
	 * lues ou non : une page sans ferme à lire dit par lui si c'est le partage qui manque.
	 *
	 * `$network` est la portée que l'adresse demande (`isNetworkScope()`). Sous toute la bibliothèque, la population ne
	 * se lit pas, elle ouvre l'onglet ; le champ compte alors les fermes du parc (`structuresLibrary`), celles que
	 * l'affiche de la communauté annonce.
	 *
	 * @return array{cStructure: \Collection, network: bool, structuresLibrary: int, structuresAll: int, structuresSharing: int, sections: array<int, int>, departments: array<string, int>, department: ?string}
	 */
	public static function getPopulation(\structure\Structure $eStructureCommunity, \Collection $cStructure, \Collection $cStructureCommunity, \Collection $cSection, ?string $department, bool $network): array {

		$cStructureSharing = \structure\AffiliationLib::findSharing($eStructureCommunity, $cStructureCommunity, 'shareProduction');
		$cStructureAll = self::findReading($cStructureSharing);
		$cStructurePopulation = $cStructureAll->find(fn(\structure\Structure $eStructure) => $cStructure->offsetExists($eStructure['id']));

		$sections = [];

		// countStructures() parcourt les sous-groupes : la boucle tourne sur leurs ids, pas sur leur curseur.
		foreach($cSection->getIds() as $section) {
			$sections[$section] = \structure\SectionLib::countStructures($eStructureCommunity, $cStructureAll, $cSection, [$section], FALSE);
		}

		$cSystem = \structure\SystemLib::getByStructures($cStructurePopulation);

		$departments = [];

		foreach($cStructurePopulation as $eStructure) {

			$code = $cSystem[$eStructure['id']]['placeDepartment'] ?? NULL;

			if($code !== NULL and array_key_exists($code, \structure\SchoolLib::DEPARTMENTS)) {
				$departments[$code] = ($departments[$code] ?? 0) + 1;
			}

		}

		ksort($departments, SORT_STRING);

		if($department !== NULL and array_key_exists($department, $departments)) {
			$cStructurePopulation = $cStructurePopulation->find(fn(\structure\Structure $eStructure) => ($cSystem[$eStructure['id']]['placeDepartment'] ?? NULL) === $department);
		} else {
			$department = NULL;
		}

		return [
			'cStructure' => $cStructurePopulation,
			'network' => $network,
			'structuresLibrary' => \aggregate\CultivationMonthLib::get()['structures'],
			'structuresAll' => $cStructureAll->count(),
			'structuresSharing' => $cStructureSharing->find(fn(\structure\Structure $eStructure) => $cStructure->offsetExists($eStructure['id']))->count(),
			'sections' => $sections,
			'departments' => $departments,
			'department' => $department,
		];

	}

	/**
	 * Les fermes de la fiche d'une variété, ouverte en panneau hors de `CommunityAction` : le sous-groupe se valide
	 * par les méthodes de `SectionLib` qu'emploie `CommunityAction::prepareSection()`, contre ceux que la portée du
	 * lecteur lui laisse, et l'id que l'adresse porte ne vaut rien d'autre. Rend les fermes, et la portée validée que les liens du panneau gardent.
	 *
	 * @return array{cStructure: \Collection, network: bool, section: ?int, departement: ?string}
	 */
	public static function getPopulationOfPanel(\structure\Structure $eStructureCommunity, \user\User $eUser, ?int $network, ?string $section, ?string $department): array {

		$cAffiliation = \structure\AffiliationLib::getByCommunity($eStructureCommunity);
		$cStructureCommunity = \structure\AffiliationLib::findVisible($eStructureCommunity, \structure\AffiliationLib::groupByStructure($cAffiliation, $eUser));

		\structure\AffiliationLib::fillStructureMembers($cAffiliation, $cStructureCommunity);

		$scope = \structure\SectionLib::getScope($eStructureCommunity);
		$cSection = \structure\SectionLib::filterByScope(\structure\SectionLib::getByStructure($eStructureCommunity), $scope);

		$eSection = \structure\SectionLib::getSelected($cSection, $section);

		$cStructure = ($eSection->empty() and $scope === NULL) ?
			$cStructureCommunity :
			\structure\SectionLib::getStructures($eStructureCommunity, $cStructureCommunity, $cSection, $eSection->notEmpty() ? [$eSection['id']] : $scope, $scope !== NULL);

		$population = self::getPopulation($eStructureCommunity, $cStructure, $cStructure, new \Collection(), $department, self::isNetworkScope($network, $eSection, $department));

		return [
			'cStructure' => $population['cStructure'],
			'network' => $population['network'],
			'section' => $eSection->empty() ? NULL : $eSection['id'],
			'departement' => $population['department'],
		];

	}

	/**
	 * Les séries d'une saison que les fermes de la population implantent sur l'espèce, par mois d'implantation puis par
	 * ferme, que la page de l'espèce montre sous les variétés de chaque mois (décidé le 2026-12-16). Le mois est celui que
	 * le calendrier donne à une culture, celui de sa semaine d'implantation (`CultivationProjectionLib::getMonth()`),
	 * sous l'implantation, le mode, le climat et l'altitude que les filtres retiennent : une ligne de la frise est une
	 * culture que le calendrier du même mois compterait. La saison est l'une de celles des fermes, celle que la
	 * comparaison ouvre.
	 *
	 * ⚠️ Chaque ferme se lit dans sa base, et seulement celles de `$cStructure`, la population de ce réseau : le droit de
	 * lire une ferme (`Structure::canRead()`) vaut par son partage à n'importe quel groupe du lecteur, et ne décide ici
	 * que du lien vers ses séries (`canReadSeries`).
	 *
	 * ⚠️ Le premier geste seul, de chaque nature, comme la comparaison (`CompareLib::fillActions()`) : un premier semis
	 * et une première plantation. Une série qui sème six fois poserait six points serrés sur sa ligne.
	 *
	 * @return array{cStructure: \Collection, eConfiguration: \map\Configuration, season: int, months: array<int, array<int, \Collection>>}
	 */
	public static function getSeries(\Collection $cStructure, \reference\Plant $ePlant, array $filters): array {

		$season = \series\CompareLib::getSeasonDefault(\series\CompareLib::getSeasons($cStructure));

		$cultivationsByStructure = \structure\StructureLib::runByStructures(self::findByPlace($cStructure, $filters), fn(\structure\Structure $eStructure) => \series\CultivationLib::getByPlantReference($eStructure, $ePlant, $season, $filters['action']));

		$months = [];

		foreach($cultivationsByStructure as $structure => $cCultivation) {

			foreach($cCultivation as $eCultivation) {

				// Un mode retenu garde aussi les séries mixtes, comme le calendrier (`CultivationCropPlanLib::isModeIn()`).
				if($filters['mode'] !== NULL and in_array($eCultivation['series']['mode'], [$filters['mode'], \series\Series::MIX], TRUE) === FALSE) {
					continue;
				}

				$gestures = [];

				foreach($eCultivation['cTask'] as $eTask) {
					$gestures[($eTask['action']['fqn'] === ACTION_PLANTATION) ? 'planting' : 'sowing'] ??= $eTask;
				}

				$eCultivation['cTask'] = new \Collection(array_values($gestures));

				// La semaine 53 se replie sur la 52, comme la projection le fait de toute culture.
				$month = \aggregate\CultivationProjectionLib::getMonth(min(52, $eCultivation['startWeek']));

				$months[$month][$structure] ??= new \Collection();
				$months[$month][$structure][$eCultivation['id']] = $eCultivation;

			}

		}

		\structure\AffiliationLib::fillCommunitiesByStructures($cStructure, \user\ConnectionLib::getOnline());

		foreach($cStructure as $eStructure) {
			$eStructure['canReadSeries'] = $eStructure->canRead();
		}

		return [
			'cStructure' => $cStructure,
			'eConfiguration' => \series\CompareLib::getCalendar(),
			'season' => $season,
			'months' => $months,
		];

	}

	/**
	 * Les fermes que le climat et l'altitude des filtres gardent, comme le calendrier les juge
	 * (`aggregate\CultivationCropPlanLib::findByFilters()`) : le climat de la ferme, et le palier de l'altitude de son
	 * système, qu'une ferme sans altitude ne passe pas. Quand le calendrier retombe sur tous les climats
	 * (`climateFallback`, `CommunityLib::getCropPlanPage()`), la frise les prend tous aussi.
	 */
	private static function findByPlace(\Collection $cStructure, array $filters): \Collection {

		if($filters['climate'] !== NULL and $filters['climateFallback'] === FALSE) {
			$climates = \aggregate\CalendarLib::getClimateByStructures($cStructure->getIds());
			$cStructure = $cStructure->find(fn(\structure\Structure $eStructure) => ($climates[$eStructure['id']] ?? NULL) === $filters['climate']);
		}

		if($filters['altitude'] !== NULL) {
			$cSystem = \structure\SystemLib::getByStructures($cStructure);
			$cStructure = $cStructure->find(fn(\structure\Structure $eStructure) => (
				$cSystem->offsetExists($eStructure['id']) and
				\aggregate\CultivationCropPlanLib::getAltitude($cSystem[$eStructure['id']]['altitude']) === $filters['altitude']
			));
		}

		return $cStructure;

	}

	/**
	 * Lit la bibliothèque sur ces fermes, planchers d'anonymat levés, le temps de `$callback`. Sans aucune ferme, rien ne
	 * se lit : le plancher levé ne vaut que borné à une population.
	 */
	public static function read(\Collection $cStructure, \Closure $callback): mixed {

		return \aggregate\CultivationFloorLib::withNetwork($cStructure->getIds(), $callback);

	}

	/**
	 * Celles qui, parmi les fermes qui partagent leur production avec le lecteur, consentent à l'agrégat et y ont au
	 * moins une culture : le champ Périmètre compte les fermes que la bibliothèque lit, pas celles qui ne lui apportent
	 * rien.
	 */
	private static function findReading(\Collection $cStructureSharing): \Collection {

		if($cStructureSharing->empty()) {
			return new \Collection();
		}

		$consenting = \structure\Structure::model()
			->select(['id'])
			->whereId('IN', $cStructureSharing)
			->whereStatus(\structure\Structure::ACTIVE)
			->whereConsentData(TRUE)
			->getColumn('id');

		$reading = \aggregate\CultivationLib::getStructuresOnline($consenting);

		return $cStructureSharing->find(fn(\structure\Structure $eStructure) => in_array($eStructure['id'], $reading, TRUE));

	}

}
?>
