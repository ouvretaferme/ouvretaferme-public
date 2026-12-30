<?php
namespace plant;

/**
 * Les mots du référentiel (`reference\PlantTag`) que dit le nom d'une variété de structure : « Batavia rouge » porte
 * « batavia » et « rouge ».
 *
 * Un nom ne donne tous ses mots que si chacun des siens est connu, et n'en donne aucun quand deux se contredisent
 * (`EXCLUSIVES`), sauf quand l'un l'emporte (`PRECEDENCES`) (décidé le 2026-12-26). `COMPANIONS` dit les mots inconnus admis
 * à côté d'un seul. À côté d'un mot inconnu, il ne donne que son type (`TYPES`), et « F1 » avec lui : « Batavia rouge
 * Granor » porte « batavia » (décidé le 2026-12-27).
 *
 * Les listes d'ici ne rejoignent pas `VarietyVocabularyLib`, qui sert au rattachement et où ni couleur ni type n'entre.
 */
class VarietyTagLib {

	/** L'accord d'un mot, ramené à la forme qu'il partage avec celui du référentiel, qui porte tantôt l'une, tantôt l'autre. */
	private const AGREEMENTS = [
		'allongee' => 'allonge',
		'blanche' => 'blanc',
		'longue' => 'long',
		'musquee' => 'musque',
		'noire' => 'noir',
		'ronde' => 'rond',
		'verte' => 'vert',
		'violette' => 'violet',
	];

	/** Un singulier qui finit comme un pluriel. */
	private const INVARIABLES = ['doux', 'epineux'];

	/** Ce que les structures écrivent pour un mot du référentiel, faute d'usage comprise. */
	private const SYNONYMS = [
		'buternut' => 'butternut',
		'iceberg' => 'pommee',
		'potimaron' => 'potimarron',
		'spagetti' => 'spaghetti',
		'spagheti' => 'spaghetti',
		'spaguetti' => 'spaghetti',
	];

	/** Le premier l'emporte sur le second, qui ne dit rien de plus : charentais et galia jaunissent en mûrissant. */
	private const PRECEDENCES = [
		'butternut' => 'musquee',
		'charentais' => 'jaune',
		'galia' => 'jaune',
		'potimarron' => 'potiron',
	];

	/**
	 * Le mot qui dit la couleur de ce type, à la place d'un autre : « verte » et « blonde » disent la même (décidé le 2026-12-27).
	 */
	private const COLOURS = [
		'batavia' => ['verte' => 'blonde'],
		'feuille-de-chene' => ['blonde' => 'verte'],
	];

	/** Les mots connus qui ne disent rien de plus : ils ne font pas renoncer et ne s'écrivent pas. */
	private const SILENT = ['a', 'mini', 'moschata'];

	/** Des mots inconnus qui ne disent rien de plus à côté du mot en clé, et restent inconnus partout ailleurs. */
	private const COMPANIONS = [
		'spaghetti' => ['vegetal', 'vegetale', 'vegetaux'],
	];

	/**
	 * Des mots du référentiel qui disent où la structure cultive, pas ce qu'est sa variété. Ils ne font pas renoncer, même là
	 * où l'espèce ne les accepte pas, et ne s'écrivent pas.
	 */
	private const PLACES = ['plein-champ', 'sous-abri'];

	/**
	 * Les mots qui disent ce qu'est une courge, une laitue ou un melon, quel que soit le reste de son nom. « Beurre » n'en est
	 * pas : l'espèce haricot l'accepte, et il accompagne « pommée » chez la laitue.
	 */
	private const TYPES = [
		'butternut', 'citrouille', 'musquee', 'potimarron', 'potiron', 'spaghetti',
		'batavia', 'feuille-de-chene', 'pommee', 'romaine', 'rougette', 'sucrine',
		'charentais', 'galia',
	];

	/** Deux mots d'une même ligne se contredisent. */
	private const EXCLUSIVES = [
		['potimarron', 'butternut', 'potiron', 'citrouille', 'spaghetti'],
		['charentais', 'galia', 'jaune', 'vert'],
		['batavia', 'feuille-de-chene', 'pommee', 'romaine', 'sucrine', 'rougette'],
		['blanc', 'blanche', 'bleu', 'jaune', 'noir', 'noire', 'orange', 'rose', 'rouge', 'vert', 'verte', 'violet', 'violette', 'brune', 'blonde', 'chocolat', 'multicolore'],
		['rond', 'ronde', 'long', 'longue', 'demi-long', 'plat', 'carre', 'allonge', 'allongee'],
		['nain', 'grimpant'],
		['nain', 'a-rames'],
		['ete', 'automne', 'hiver', 'printemps'],
		['doux', 'fort'],
		['doux', 'pop-corn'],
		['chair-ferme', 'chair-tendre'],
		['lisse', 'epineux'],
	];

	/**
	 * Les mots de chaque nom de `$names` pour l'espèce de la structure, ids de `reference\PlantTag`, dans l'ordre des noms.
	 */
	public static function getByPlant(Plant $ePlant, array $names): array {

		$ePlantReference = self::getPlantReference($ePlant);

		if($ePlantReference->empty()) {
			return array_fill(0, count($names), []);
		}

		$cPlantTag = self::getAccepted(new \Collection([$ePlantReference]));

		return array_map(fn(string $name) => self::getByName($name, $ePlantReference, $cPlantTag), array_values($names));

	}

	/**
	 * L'espèce du référentiel telle que `getByName()` la lit.
	 */
	public static function getPlantReference(Plant $ePlant): \reference\Plant {

		$ePlantReference = \reference\PlantVarietyNameLib::getPlantReference($ePlant);

		if($ePlantReference->empty()) {
			return new \reference\Plant();
		}

		return \reference\Plant::model()
			->select(['id', 'fqn', 'name', 'tagsAccepted'])
			->whereId($ePlantReference)
			->get();

	}

	/**
	 * Les mots du nom `$name`, ids dans l'ordre où l'espèce les accepte. Un nom qui ne se lit pas en entier ne donne que son
	 * type, et aucun mot quand il en dit plusieurs, aucun, ou la moitié d'un mot composé.
	 *
	 * `$cPlantTag` porte au moins les mots que l'espèce accepte. « F1 » accompagne d'autres mots et ne vient jamais seul :
	 * à lui seul il ne dit pas ce qu'est la variété, et l'écran de notation le propose déjà.
	 */
	public static function getByName(string $name, \reference\Plant $ePlantReference, \Collection $cPlantTag): array {

		$ePlantReference->expects(['fqn', 'name', 'tagsAccepted']);

		$fqns = [];

		foreach($cPlantTag as $ePlantTag) {
			$fqns[$ePlantTag['id']] = $ePlantTag['fqn'];
		}

		$accepted = [];

		foreach($ePlantReference['tagsAccepted'] as $tag) {

			if(isset($fqns[$tag])) {
				$accepted[$fqns[$tag]] = $tag;
			}

		}

		$words = self::getWords($name, array_keys($accepted));
		$forms = array_map(self::getForm(...), $words);

		$found = self::extract($forms, array_diff(array_keys($accepted), [PlantSetting::TAG_F1, ...self::PLACES]));

		// Un lieu se retire en entier, pour que « plein » seul reste un mot inconnu
		self::extract($forms, self::PLACES);

		if($found === []) {
			return [];
		}

		$isKnown = self::isNeutral($words, $forms, $found, $ePlantReference);

		foreach(self::PRECEDENCES as $first => $second) {

			if(in_array($first, $found, TRUE)) {
				$found = array_diff($found, [$second]);
			}

		}

		foreach(array_intersect_key(self::COLOURS, array_flip($found)) as $colours) {
			$found = array_map(fn(string $fqn) => $colours[$fqn] ?? $fqn, $found);
		}

		foreach(self::EXCLUSIVES as $exclusive) {

			if(count(array_intersect($exclusive, $found)) > 1) {
				return [];
			}

		}

		if($isKnown === FALSE) {

			$found = array_intersect($found, self::TYPES);

			if(count($found) !== 1 or self::hasHalf($forms, array_diff([...array_keys($accepted), ...self::PLACES], $found))) {
				return [];
			}

		}

		if(VarietyRatingLib::isHybridName($name)) {
			$found[] = PlantSetting::TAG_F1;
		}

		return array_values(array_intersect_key($accepted, array_flip($found)));

	}

	/**
	 * Pose les mots de son nom sur chaque variété de la structure connectée qui n'en porte aucun et sur laquelle elle ne
	 * s'est pas prononcée. Rend le nombre de variétés écrites.
	 *
	 * Rejouée aussitôt, elle n'en écrit aucune. Plus tard, elle rendrait son mot à une variété dont la structure l'a retiré
	 * avant de supprimer son avis : rien ne la distingue plus d'une variété jamais regardée.
	 *
	 * Une migration l'appelle : elle nomme ses colonnes, une base qui la rejoue n'ayant pas encore celles qu'une
	 * sélection par défaut gagnera ensuite.
	 */
	public static function fillByStructure(\structure\Structure $eStructure): int {

		Variety::model()->beginTransaction();

		try {

			// `whereTags([])` ne trouve aucune ligne : la colonne est en json, comparée à un texte. La table entière se lit :
			// une base ne porte que les variétés de sa structure, et aucun index ne dirait celles qui n'ont pas de mot
			$cVariety = Variety::model()
				->select(['id', 'name', 'ratingStatus', 'ratingOverall', 'ratingComment', 'plant' => ['reference']])
				->whereStructure($eStructure)
				->where('JSON_LENGTH(tags) = 0')
				->option('for-update')
				->getCollection()
				->find(fn(Variety $eVariety) => (
					VarietyRatingLib::isUndecided($eVariety) and
					$eVariety['plant']->notEmpty() and
					// Une espèce supprimée sans sa variété ne rend que son numéro
					$eVariety['plant']->offsetExists('reference') and
					$eVariety['plant']['reference']->notEmpty()
				));

			$written = 0;

			foreach(self::groupByTags($cVariety) as ['tags' => $tags, 'ids' => $ids]) {
				$written += VarietyLib::updateTags($eStructure, $ids, $tags);
			}

		} catch(\Throwable $e) {

			Variety::model()->rollBack();

			throw $e;

		}

		Variety::model()->commit();

		return $written;

	}

	/**
	 * Les variétés dont le nom donne des mots, rassemblées par liste de mots.
	 */
	private static function groupByTags(\Collection $cVariety): array {

		if($cVariety->empty()) {
			return [];
		}

		$references = [];

		foreach($cVariety as $eVariety) {
			$references[$eVariety['plant']['reference']['id']] = TRUE;
		}

		$cPlantReference = \reference\Plant::model()
			->select(['id', 'fqn', 'name', 'tagsAccepted'])
			->whereId('IN', array_keys($references))
			->getCollection(index: 'id');

		$cPlantTag = self::getAccepted($cPlantReference);

		$groups = [];

		foreach($cVariety as $eVariety) {

			$referenceId = $eVariety['plant']['reference']['id'];

			// Une espèce retirée du référentiel laisse son numéro à celle de la structure
			if($cPlantReference->offsetExists($referenceId) === FALSE) {
				continue;
			}

			$tags = self::getByName($eVariety['name'], $cPlantReference[$referenceId], $cPlantTag);

			if($tags === []) {
				continue;
			}

			$key = implode(',', $tags);

			$groups[$key] ??= ['tags' => $tags, 'ids' => []];
			$groups[$key]['ids'][] = $eVariety['id'];

		}

		return $groups;

	}

	/** Les mots que ces espèces du référentiel acceptent. */
	private static function getAccepted(\Collection $cPlantReference): \Collection {

		$tags = array_unique(array_merge(...array_values($cPlantReference->getColumn('tagsAccepted'))));

		if($tags === []) {
			return new \Collection();
		}

		return \reference\PlantTag::model()
			->select(['id', 'fqn'])
			->whereId('IN', $tags)
			->getCollection();

	}

	/**
	 * Les mots du nom, sans ceux de liaison. « fdc » vaut les deux de « feuille de chêne », là où l'espèce a ce type.
	 */
	private static function getWords(string $name, array $accepted): array {

		// `VarietyVocabularyLib::getWords()` coupe le mot sur la ligature, et le rattachement compte sur elle telle quelle
		$name = str_replace(['œ', 'Œ'], 'oe', $name);

		// « Non pommée » et « Faux potimarron » ne disent pas ce type : les deux mots n'en font qu'un, inconnu
		$name = preg_replace('/\b(non|faux|fausses?)[\s-]+/iu', '$1', $name);

		$words = VarietyVocabularyLib::getWords($name);

		$position = array_search('fdc', $words, TRUE);

		if($position !== FALSE and in_array('feuille-de-chene', $accepted, TRUE)) {
			array_splice($words, $position, 1, ['feuille', 'chene']);
		}

		return self::withoutLinks($words);

	}

	private static function withoutLinks(array $words): array {
		return array_values(array_diff($words, VarietyVocabularyLib::LINKS, ['a']));
	}

	/** La forme sur laquelle se comparent un mot du nom et un mot du référentiel. */
	private static function getForm(string $word): string {

		if(strlen($word) >= 4 and in_array($word, self::INVARIABLES, TRUE) === FALSE) {
			$word = preg_replace('/[sx]$/', '', $word);
		}

		$word = self::SYNONYMS[$word] ?? $word;

		return self::AGREEMENTS[$word] ?? $word;

	}

	/**
	 * Les fqn de `$fqns` que disent ces formes, chacune remplacée par NULL une fois lue.
	 */
	private static function extract(array &$forms, array $fqns): array {

		$candidates = [];

		foreach($fqns as $fqn) {
			$candidates[$fqn] = self::getParts($fqn);
		}

		// « demi-long » se lit avant « long »
		uasort($candidates, fn(array $first, array $second) => count($second) <=> count($first));

		$found = [];

		foreach($candidates as $fqn => $candidate) {

			for($position = 0; $position <= count($forms) - count($candidate); $position++) {

				if(array_slice($forms, $position, count($candidate)) === $candidate) {

					array_splice($forms, $position, count($candidate), array_fill(0, count($candidate), NULL));
					$found[] = $fqn;

					break;

				}

			}

		}

		return $found;

	}

	/** Un des mots qui restent est la moitié d'un des mots composés de `$fqns`. */
	private static function hasHalf(array $forms, array $fqns): bool {

		$halves = array_merge(...array_map(self::getParts(...), array_filter($fqns, fn(string $fqn) => str_contains($fqn, '-'))));

		return array_intersect(array_filter($forms), $halves) !== [];

	}

	/** Les formes des mots de `$fqn`, sans ceux de liaison. */
	private static function getParts(string $fqn): array {
		return array_map(self::getForm(...), self::withoutLinks(explode('-', $fqn)));
	}

	/**
	 * Aucun mot du nom ne reste à expliquer. L'espèce se dit au pluriel comme au singulier, un mot déjà lu se répète.
	 */
	private static function isNeutral(array $words, array $forms, array $found, \reference\Plant $ePlantReference): bool {

		$neutral = VarietyVocabularyLib::getNeutral($ePlantReference) + array_fill_keys(self::SILENT, TRUE);

		$known = array_map(self::getForm(...), [
			...explode('-', $ePlantReference['fqn']),
			...VarietyVocabularyLib::getWords($ePlantReference['name']),
			...array_filter($found, fn(string $fqn) => str_contains($fqn, '-') === FALSE),
			...array_merge(...array_values(array_intersect_key(self::COMPANIONS, array_flip($found)))),
		]);

		foreach($forms as $position => $form) {

			if(
				$form !== NULL and
				in_array($form, $known, TRUE) === FALSE and
				VarietyVocabularyLib::isNeutral($words[$position], $neutral) === FALSE
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

}
?>
