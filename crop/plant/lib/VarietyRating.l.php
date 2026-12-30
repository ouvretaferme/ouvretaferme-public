<?php
namespace plant;

/**
 * Notation des variétés.
 *
 * L'avis d'une structure sur une variété vit sur la variété elle-même
 * (`ratingOverall`, `ratingComment`) : une variété appartient toujours à une
 * structure, celles qui n'en ont pas ne sont jamais évaluées. Ce module ne porte
 * que le détail par critère.
 */
class VarietyRatingLib extends VarietyRatingCrud {

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['variety', 'criterion', 'value'];
	}

	/**
	 * Les espèces légumières que la structure cultive, chacune portant ses variétés
	 * dans `cVariety`, de la plus employée à la moins employée.
	 *
	 * Le légume se lit sur l'espèce, pas sur la variété : la campagne ne couvre que le
	 * légume, et ce qui n'en est pas (l'arbre fruitier, l'aromatique, l'engrais vert
	 * qui n'est même pas une espèce) n'a rien à faire dans la liste de notation.
	 *
	 * Une seule requête pour tout l'écran : `series\Slice` n'a pas d'index
	 * exploitable ici, chaque passage est un scan complet de la table. Les variétés
	 * déjà notées sont rendues elles aussi : elles ne coûtent rien de plus, et la
	 * liste ne change pas d'ordre quand on note.
	 */
	public static function getByStructure(\structure\Structure $eStructure): \Collection {

		$select = Variety::getSelection();
		$select['plant'] = ['structure', 'fqn', 'name', 'vignette', 'productions', 'criteria', 'reference'];

		$cSlice = \series\Slice::model()
			->select([
				'variety' => $select,
				'total' => new \Sql('COUNT(DISTINCT series)', 'int'),
			])
			->whereStructure($eStructure)
			->whereVariety('NOT IN', [PlantSetting::VARIETY_UNKNOWN, PlantSetting::VARIETY_MIX])
			->group(['variety'])
			// Départage nécessaire : sans lui, les égalités d'usage laissent MySQL
			// libre de changer l'ordre d'une requête à l'autre, et l'écran ne montre
			// pas deux fois les mêmes variétés en tête d'espèce.
			->sort(new \Sql('total DESC, variety ASC'))
			->getCollection();

		// Le relevé d'usage de toutes les variétés en une requête : la ligne repliée
		// l'annonce, et l'index (structure, variety) le rend au même prix que la
		// liste elle-même.
		$usages = VarietyLib::getUsageByStructure($eStructure);

		PlantLib::reportWithoutProductions($cSlice->getColumnCollection('variety')->getColumnCollection('plant'));

		$cPlant = new \Collection();

		foreach($cSlice as $eSlice) {

			$eVariety = $eSlice['variety'];
			$ePlant = $eVariety['plant'];

			if($ePlant->acceptRating() === FALSE) {
				continue;
			}

			// Ignorée une fois, ignorée pour de bon : la liste ne la propose plus, et
			// c'est la seule façon pour une structure de sortir de sa liste une variété
			// sur laquelle elle n'a rien à dire.
			if($eVariety['ratingStatus'] === Variety::SKIPPED) {
				continue;
			}

			$eVariety['usage'] = $usages[$eVariety['id']];

			if($cPlant->offsetExists($ePlant['id']) === FALSE) {
				$ePlant['cVariety'] = new \Collection();
				$cPlant[$ePlant['id']] = $ePlant;
			}

			$cPlant[$ePlant['id']]['cVariety'][] = $eVariety;

		}

		return $cPlant->sort(['name' => SORT_ASC]);

	}

	/**
	 * Les variétés des séries qu'on vient de clôturer que la structure n'a pas encore évaluées, ou dont la note a
	 * plus de `PlantSetting::RATING_REFRESH_YEARS` ans, rangées comme `getByStructure()` : par espèce, chacune
	 * portant ses variétés dans `cVariety`, triées par nom. Chaque espèce porte aussi ses critères
	 * (`cPlantCriterion`, `cPlantCriterionCompletion`) et chaque variété ses notes par critère (`cVarietyRating`) :
	 * la ligne les ouvre dès qu'on lui pose des étoiles, comme le tiroir de Variétés préférées.
	 *
	 * Une variété ignorée ne revient pas, une espèce qui n'est pas un légume n'entre pas dans la campagne.
	 */
	public static function getToRateBySeries(\structure\Structure $eStructure, \Collection $cSeries): \Collection {

		$select = Variety::getSelection();
		$select['plant'] = ['structure', 'fqn', 'name', 'vignette', 'productions', 'criteria', 'reference'];

		$cSlice = \series\Slice::model()
			->select([
				'variety' => $select,
			])
			->whereStructure($eStructure)
			->whereSeries('IN', $cSeries)
			->whereVariety('NOT IN', [PlantSetting::VARIETY_UNKNOWN, PlantSetting::VARIETY_MIX])
			->group(['variety'])
			->getCollection();

		$refreshBefore = date('Y-m-d', \Clock::shift('- '.PlantSetting::RATING_REFRESH_YEARS.' year'));

		$usages = NULL;
		$cPlant = new \Collection();

		PlantLib::reportWithoutProductions($cSlice->getColumnCollection('variety')->getColumnCollection('plant'));

		foreach($cSlice as $eSlice) {

			$eVariety = $eSlice['variety'];
			$ePlant = $eVariety['plant'];

			if(
				$ePlant->acceptRating() === FALSE or
				$eVariety['ratingStatus'] === Variety::SKIPPED or
				(
					$eVariety['ratingStatus'] === Variety::RATED and
					$eVariety['ratedAt'] !== NULL and
					$eVariety['ratedAt'] > $refreshBefore
				)
			) {
				continue;
			}

			// Le relevé d'usage de la structure entière, lu une fois et seulement s'il reste une variété à évaluer
			$usages ??= VarietyLib::getUsageByStructure($eStructure);
			$eVariety['usage'] = $usages[$eVariety['id']];

			if($cPlant->offsetExists($ePlant['id']) === FALSE) {
				$ePlant['cVariety'] = new \Collection();
				$cPlant[$ePlant['id']] = $ePlant;
			}

			$cPlant[$ePlant['id']]['cVariety'][$eVariety['id']] = $eVariety;

		}

		if($cPlant->empty()) {
			return $cPlant;
		}

		$varieties = [];

		foreach($cPlant as $ePlant) {
			$varieties = array_merge($varieties, $ePlant['cVariety']->getIds());
		}

		$cVarietyRatingByVariety = VarietyRating::model()
			->select(['id', 'variety', 'criterion', 'value'])
			->whereStructure($eStructure)
			->whereVariety('IN', $varieties)
			->getCollection(index: ['variety', 'criterion']);

		foreach($cPlant as $ePlant) {

			$ePlant['cPlantCriterion'] = \reference\PlantCriterionLib::getByPlant($ePlant);
			$ePlant['cPlantCriterionCompletion'] = \reference\PlantCriterionLib::getCompletion($ePlant, $ePlant['cPlantCriterion'], PlantSetting::PLANT_CRITERIA_RATING_MAX);

			foreach($ePlant['cVariety'] as $eVariety) {
				$eVariety['cVarietyRating'] = $cVarietyRatingByVariety[$eVariety['id']] ?? new \Collection();
			}

			$ePlant['cVariety']->sort(['name' => SORT_ASC]);

		}

		return $cPlant->sort(['name' => SORT_ASC]);

	}

	/**
	 * Les notes par critère d'une variété, indexées par critère.
	 */
	public static function getByVariety(\structure\Structure $eStructure, Variety $eVariety): \Collection {

		if($eVariety->empty()) {
			return new \Collection();
		}

		return VarietyRating::model()
			->select(['id', 'criterion', 'value'])
			->whereStructure($eStructure)
			->whereVariety($eVariety)
			->getCollection(index: 'criterion');

	}

	/**
	 * Les avis des structures sur une référence : la note globale et les critères, chacun à son
	 * seuil, lus dans la table commune des votes, qui ne rend que les structures consentantes.
	 */
	public static function getCommunityByReference(\reference\PlantVariety $ePlantVariety): array {

		$cVarietyRating = \aggregate\VarietyRatingLib::getByReferences([$ePlantVariety['id']]);

		$overall = [];
		$valuesByCriterion = [];

		foreach($cVarietyRating as $eVarietyRating) {

			$structureId = $eVarietyRating['structure']['id'];

			if($eVarietyRating['overall'] !== NULL) {
				$overall[$structureId][] = $eVarietyRating['overall'];
			}

			foreach($eVarietyRating['criteria'] as $criterionId => $value) {
				$valuesByCriterion[$criterionId][$structureId][] = $value;
			}

		}

		$cPlantCriterion = \reference\PlantCriterionLib::getByIds(array_keys($valuesByCriterion), ['id', 'name', 'status'], index: 'id');

		$rows = [];

		foreach($valuesByCriterion as $criterionId => $values) {

			// Un critère retiré ne se note plus : sa note dit un passé que l'écran de notation ne montre plus. Le json
			// ne tient pas de clé étrangère, et un critère supprimé du référentiel y reste comme un critère retiré.
			if(
				$cPlantCriterion->offsetExists($criterionId) === FALSE or
				$cPlantCriterion[$criterionId]['status'] !== \reference\PlantCriterion::ACTIVE
			) {
				continue;
			}

			$average = VarietyLib::getCommunityAverage($values);

			if($average !== NULL) {
				$rows[] = ['name' => $cPlantCriterion[$criterionId]['name']] + $average;
			}

		}

		usort($rows, fn($first, $second) => [$second['structures'], $first['name']] <=> [$first['structures'], $second['name']]);

		return [
			'overall' => VarietyLib::getCommunityAverage($overall),
			'criteria' => $rows,
		];

	}

	/**
	 * Remplace les notes par critère d'une variété par celles qu'on lui donne : table
	 * rase puis recréation, ce qui traite d'un coup les ajouts, les modifications et
	 * les critères repassés à zéro étoile.
	 *
	 * Appelée depuis VarietyLib::update(), qui porte déjà la transaction et recopie
	 * ensuite l'avis entier dans la table commune des votes.
	 */
	public static function replaceCollection(\structure\Structure $eStructure, Variety $eVariety, \Collection $cVarietyRating): void {

		foreach(self::getByVariety($eStructure, $eVariety) as $eVarietyRatingExisting) {
			self::delete($eVarietyRatingExisting);
		}

		foreach($cVarietyRating as $eVarietyRating) {
			self::create($eVarietyRating);
		}

	}

	public static function buildFromInput(Variety $eVariety, array $input): \Collection {

		$eVariety->expects(['structure']);

		// Exactement ce que la carte propose : ses critères et ceux de la communauté.
		// Une note portée sur un critère absent d'ici est écartée sans un mot, donc les
		// deux listes doivent rester celles de l'écran.
		$cPlantCriterion = \reference\PlantCriterionLib::getByPlant($eVariety['plant']);

		$cPlantCriterion->mergeCollection(
			\reference\PlantCriterionLib::getCompletion($eVariety['plant'], $cPlantCriterion, PlantSetting::PLANT_CRITERIA_RATING_MAX),
			reindex: FALSE
		);

		$cVarietyRating = new \Collection();

		foreach((array)($input['value'] ?? []) as $criterionId => $value) {

			if($cPlantCriterion->offsetExists((int)$criterionId) === FALSE) {
				continue;
			}

			if($value === '') {
				continue;
			}

			$eVarietyRating = new VarietyRating([
				'structure' => $eVariety['structure'],
				'variety' => $eVariety,
				'criterion' => $cPlantCriterion[(int)$criterionId],
			]);

			$eVarietyRating->buildIndex(['value'], $input, $criterionId, new \PropertyList('create'));

			$cVarietyRating[(int)$criterionId] = $eVarietyRating;

		}

		return $cVarietyRating;

	}

	/**
	 * Le nom annonce-t-il un hybride ?
	 *
	 * La règle vit ici seule : elle sert à précocher le mot sur une variété, et à
	 * décider quelles espèces le proposent. Deux écritures de la même règle
	 * divergeraient au premier ajustement. « Non F1 » et « sans F1 » disent le contraire.
	 */
	public static function isHybridName(string $name): bool {
		return (
			preg_match('/f1(?![0-9])/i', $name) === 1 and
			preg_match('/\b(non|sans)[\s-]+(hybride[\s-]+)?f1/iu', $name) === 0
		);
	}

	/**
	 * La structure n'a rien dit de cette variété : ni note, ni commentaire, ni avis enregistré. L'avis se lit sur le
	 * statut : une variété notée sur ses seuls critères n'a ni note globale ni commentaire.
	 *
	 * Les mots en place ne comptent pas ici : ils viennent aussi du nom.
	 */
	public static function isUndecided(Variety $eVariety): bool {

		$eVariety->expects(['ratingStatus', 'ratingOverall', 'ratingComment']);

		return (
			$eVariety['ratingStatus'] !== Variety::RATED and
			$eVariety['ratingOverall'] === NULL and
			$eVariety['ratingComment'] === NULL
		);

	}

	/**
	 * Précoche les mots que dit le nom d'une variété sans mot (`VarietyTagLib`), sinon « F1 » quand le nom l'annonce,
	 * tant qu'elle n'a pas été notée.
	 *
	 * La règle de « F1 » le refuse suivi d'un chiffre : sans elle « BF15 » et « Antillais
	 * F10 » passeraient pour des hybrides. Elle accepte en revanche le nom collé, très
	 * répandu — « ShakiraF1 », « Cauralina HF1 » — qu'une limite de mot manquerait.
	 * Mesuré le 2026-09-01 : 6 490 variétés retenues sur 82 230, contre 6 496 pour un
	 * simple « contient F1 » et 6 464 pour la limite de mot.
	 *
	 * Rien dès que la structure s'est prononcée : son choix fait foi, et reposer un
	 * mot qu'elle a retiré serait le lui imposer.
	 */
	public static function applyDefaultTags(Variety $eVariety, \Collection $cPlantTag): void {

		$eVariety->expects(['name', 'plant', 'tags']);

		if(
			$eVariety['tags'] !== [] or
			self::isUndecided($eVariety) === FALSE or
			$cPlantTag->empty()
		) {
			return;
		}

		$ePlantReference = VarietyTagLib::getPlantReference($eVariety['plant']);

		if($ePlantReference->notEmpty()) {
			$eVariety['tags'] = VarietyTagLib::getByName($eVariety['name'], $ePlantReference, $cPlantTag);
		}

		if($eVariety['tags'] !== []) {
			return;
		}

		if(self::isHybridName($eVariety['name']) === FALSE) {
			return;
		}

		foreach($cPlantTag as $ePlantTag) {

			if($ePlantTag['fqn'] === PlantSetting::TAG_F1) {

				$eVariety['tags'] = array_values(array_unique(array_merge($eVariety['tags'], [$ePlantTag['id']])));

				return;

			}

		}

	}

	public static function deleteByVariety(Variety $eVariety): void {

		VarietyRating::model()
			->whereVariety($eVariety)
			->delete();

	}

}
?>
