<?php
namespace plant;

/**
 * Le rattachement au référentiel des variétés que les structures ont saisies et que personne n'a reconnues.
 *
 * Il ne travaille que sur les graphies déjà arbitrées (`reference\PlantVarietyName`), avec deux libertés de plus que
 * `reference\PlantVarietyNameLib` : les annotations d'un nom tombent, puis un nom peut contenir une graphie au lieu de lui
 * être égal (`match()`). Personne ne relit chaque rattachement : dans le doute, il renonce.
 *
 * Il écrit `reference` et `fqn` sur la variété, et sa référence dans la table commune des votes. Il n'ajoute pas la graphie
 * au référentiel : c'est une décision, elle passe par le journal (`VarietyJournalLib`).
 *
 * Il joue aussi les réunions du journal, ses lignes `fusion` : ce qui citait la fiche abandonnée cite la fiche gardée.
 */
class VarietyReferenceLib {

	const RULE_KEY = 'key';
	const RULE_GRAPHY = 'graphy';

	const REFUSED_UNKNOWN = 'unknown';
	const REFUSED_SEVERAL = 'several';
	const REFUSED_OTHER = 'other';
	const REFUSED_WORDS = 'words';
	const REFUSED_DETACHED = 'detached';

	const FUSION_SEVERAL = 'several';
	const FUSION_CHAINED = 'chained';
	const FUSION_ABSENT = 'absent';
	const FUSION_NAMED = 'named';
	const FUSION_PLANT = 'plant';
	const FUSION_DENOMINATION = 'denomination';

	/**
	 * Ce que le rattachement lit du référentiel et du journal, par fqn d'espèce, pour les espèces qui ont une variété :
	 *
	 *   ePlantReference   l'espèce
	 *   cPlantVariety     ses variétés, par id
	 *   detachments       les noms à ne pas rattacher, `[id de variété => [clé du nom => TRUE]]`
	 *   byKey             `[clé stricte d'une graphie => [id de variété => TRUE]]`
	 *   graphies          `[position => [mots de la graphie, id de variété]]`
	 *   index             `[mot => positions]`, pour ne confronter un nom qu'aux graphies qui partagent un mot avec lui
	 *   neutral           les mots qui ne distinguent rien dans cette espèce
	 */
	public static function getReferences(array $journal, ?string $plantFqn = NULL): array {

		$cPlantReference = \reference\Plant::model()
			->select(['id', 'fqn', 'name', 'oepp'])
			->whereFqn('!=', NULL)
			->whereFqn($plantFqn, if: $plantFqn !== NULL)
			->sort(['fqn' => SORT_ASC])
			->getCollection(index: 'fqn');

		$references = [];

		foreach($cPlantReference as $fqn => $ePlantReference) {

			$cPlantVariety = \reference\PlantVariety::model()
				->select(['id', 'fqn', 'name', 'oepp'])
				->wherePlant($ePlantReference)
				->getCollection(index: 'id');

			if($cPlantVariety->empty()) {
				continue;
			}

			$references[$fqn] = [
				'ePlantReference' => $ePlantReference,
				'cPlantVariety' => $cPlantVariety,
				'detachments' => self::getDetachments($journal, $fqn, $cPlantVariety),
				'neutral' => VarietyVocabularyLib::getNeutral($ePlantReference),
			] + self::getGraphies($ePlantReference);

		}

		return $references;

	}

	/**
	 * Un détachement du journal défait un rattachement fait à tort, et vaut pour l'avenir : la graphie qui avait fait
	 * reconnaitre le nom reste en table, et le rattacherait de nouveau au passage suivant.
	 */
	private static function getDetachments(array $journal, string $plantFqn, \Collection $cPlantVariety): array {

		$ids = [];

		foreach($cPlantVariety as $ePlantVariety) {
			$ids[$ePlantVariety['fqn']] = $ePlantVariety['id'];
		}

		$detachments = [];

		foreach($journal as [$operation, $entryPlantFqn, $varietyFqn, $name]) {

			if(
				$operation === VarietyJournalLib::DETACHEMENT and
				$entryPlantFqn === $plantFqn and
				isset($ids[$varietyFqn])
			) {
				$detachments[$ids[$varietyFqn]][VarietyLib::getNameKey($name)] = TRUE;
			}

		}

		return $detachments;

	}

	private static function getGraphies(\reference\Plant $ePlantReference): array {

		$cPlantVarietyName = \reference\PlantVarietyName::model()
			->select(['id', 'name', 'searchKey', 'variety'])
			->wherePlant($ePlantReference)
			->getCollection();

		$byKey = [];
		$graphies = [];
		$index = [];

		foreach($cPlantVarietyName as $ePlantVarietyName) {

			$varietyId = $ePlantVarietyName['variety']['id'];

			// Toutes les variétés de la clé, et non la première venue : deux graphies peuvent se réduire à la même clé en
			// désignant deux variétés séparées
			$byKey[$ePlantVarietyName['searchKey']][$varietyId] = TRUE;

			$words = VarietyVocabularyLib::getWords($ePlantVarietyName['name']);

			if($words === []) {
				continue;
			}

			$position = count($graphies);
			$graphies[$position] = [$words, $varietyId];

			foreach($words as $word) {
				$index[$word][] = $position;
			}

		}

		return ['byKey' => $byKey, 'graphies' => $graphies, 'index' => $index];

	}

	/**
	 * Les structures à parcourir, et les ids de celles qui n'ont pas de base sur ce serveur, ou dont la base ne porte pas de variétés.
	 *
	 * Avec `$notInstalled`, les structures non installées en sont aussi : une réunion finit par supprimer une fiche, que plus
	 * aucune base ne doit citer.
	 */
	public static function getStructures(bool $notInstalled = FALSE): array {

		$cStructureAll = \structure\Structure::model()
			->select(['id'])
			->whereId('NOT IN', \structure\StructureLib::getNotInstalledSql(), if: $notInstalled === FALSE)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$bases = \structure\StructureLib::getDatabasesWithTable(Variety::model()->getTable());

		$cStructure = $cStructureAll->find(fn(\structure\Structure $eStructure) => isset($bases[$eStructure['id']]));

		return [$cStructure, array_values(array_diff($cStructureAll->getIds(), $cStructure->getIds()))];

	}

	/**
	 * Ce qu'une structure, connectée par l'appelant, a à écrire, sans rien écrire :
	 *
	 *   changes      les variétés à écrire : `eVariety`, `ePlantVarietyBefore` et `ePlantVariety`, vides quand la variété n'en
	 *                a pas ou n'en a plus, et `rule`, la prise qui a conclu
	 *   held         les variétés reconnues mais laissées : `eVariety`, `ePlantVariety` et `ePlantReference`
	 *   refused      les variétés non reconnues : `eVariety`, et ce que rend `match()`
	 *   candidates   par fqn d'espèce, combien de variétés n'ont pas de référence, ou la perdent par un détachement
	 */
	public static function getPending(\structure\Structure $eStructure, array $references): array {

		$pending = ['changes' => [], 'held' => [], 'refused' => [], 'candidates' => []];

		if($references === []) {
			return $pending;
		}

		$fqns = [];

		foreach($references as $fqn => $reference) {
			$fqns[$reference['ePlantReference']['id']] = $fqn;
		}

		// Par la référence et non par le fqn, que porte une seule des espèces de la structure qui y renvoient
		$cPlant = Plant::model()
			->select(['id', 'reference'])
			->whereStructure($eStructure)
			->whereReference('IN', array_keys($fqns))
			->getCollection(index: 'id');

		if($cPlant->empty()) {
			return $pending;
		}

		$detached = array_merge(...array_values(array_map(fn(array $reference) => array_keys($reference['detachments']), $references)));

		$cVariety = Variety::model()
			->select(['id', 'name', 'plant', 'oepp', 'reference', 'createdAt'])
			->whereStructure($eStructure)
			->wherePlant('IN', $cPlant)
			->whereReference(NULL, if: $detached === [])
			->or(
				fn() => $this->whereReference(NULL),
				fn() => $this->whereReference('IN', $detached),
				if: $detached !== []
			)
			->sort(['id' => SORT_ASC])
			->getCollection();

		foreach($cVariety as $eVariety) {

			$plantFqn = $fqns[$cPlant[$eVariety['plant']['id']]['reference']['id']];
			$reference = $references[$plantFqn];

			$nameKey = VarietyLib::getNameKey($eVariety['name']);
			$ePlantVarietyBefore = new \reference\PlantVariety();

			if($eVariety['reference']->notEmpty()) {

				if(isset($reference['detachments'][$eVariety['reference']['id']][$nameKey]) === FALSE) {
					continue;
				}

				$ePlantVarietyBefore = $reference['cPlantVariety'][$eVariety['reference']['id']];

			}

			$pending['candidates'][$plantFqn] = ($pending['candidates'][$plantFqn] ?? 0) + 1;

			$match = self::match($eVariety['name'], $reference);

			if($match['variety'] !== NULL and isset($reference['detachments'][$match['variety']][$nameKey])) {
				$match = ['variety' => NULL, 'rule' => self::REFUSED_DETACHED, 'closest' => $match['variety'], 'blocking' => []];
			}

			$ePlantVariety = ($match['variety'] === NULL) ? new \reference\PlantVariety() : $reference['cPlantVariety'][$match['variety']];

			if($ePlantVariety->empty()) {

				$pending['refused'][] = ['eVariety' => $eVariety] + $match;

			} else if(self::changesDenomination($eVariety, $ePlantVariety, $reference['ePlantReference'])) {

				$pending['held'][] = [
					'eVariety' => $eVariety,
					'ePlantVariety' => $ePlantVariety,
					'ePlantReference' => $reference['ePlantReference'],
				];

				$ePlantVariety = new \reference\PlantVariety();

			}

			if($ePlantVarietyBefore->notEmpty() or $ePlantVariety->notEmpty()) {

				$pending['changes'][] = [
					'eVariety' => $eVariety,
					'ePlantVarietyBefore' => $ePlantVarietyBefore,
					'ePlantVariety' => $ePlantVariety,
					'rule' => $match['rule'],
				];

			}

		}

		return $pending;

	}

	/**
	 * Une variété sans code du ministère prend celui de sa référence avant celui de son espèce : la rattacher changerait la
	 * dénomination de sa culture au registre des traitements, sans que la structure l'ait demandé (décidé le 2026-12-26).
	 */
	private static function changesDenomination(Variety $eVariety, \reference\PlantVariety $ePlantVariety, \reference\Plant $ePlantReference): bool {

		return (
			$eVariety['oepp'] === NULL and
			$ePlantVariety['oepp'] !== NULL and
			$ePlantVariety['oepp'] !== $ePlantReference['oepp']
		);

	}

	/**
	 * Combien de variétés créées avant une date une structure, connectée par l'appelant, a encore à écrire : ce que lit le
	 * contrôle d'une migration. Une variété saisie depuis avec une annotation n'est pas reconnue à sa création, et le
	 * contrôle redemanderait une étape déjà jouée. Aucune colonne ne date le renommage d'une variété plus ancienne ni le code
	 * posé sur une variété retenue : l'un et l'autre peuvent la faire compter de nouveau, et rejouer l'étape la rattache.
	 */
	public static function countPendingBefore(\structure\Structure $eStructure, array $references, string $date): int {

		return count(array_filter(
			self::getPending($eStructure, $references)['changes'],
			fn(array $change) => $change['eVariety']['createdAt'] < $date
		));

	}

	/**
	 * Écrit les `changes` de `getPending()` dans la base de la structure connectée, références et votes ensemble, et rend
	 * ceux qu'il laisse parce que la structure a touché à la variété depuis la lecture.
	 */
	public static function write(\structure\Structure $eStructure, array $changes): array {

		if($changes === []) {
			return [];
		}

		return self::transact(function() use($eStructure, $changes) {

			$cVarietyLocked = Variety::model()
				->select(['id', 'structure', 'name', 'plant', 'oepp', 'reference', 'ratingStatus'])
				->whereStructure($eStructure)
				->whereId('IN', array_map(fn(array $change) => $change['eVariety']['id'], $changes))
				->option('for-update')
				->getCollection(index: 'id');

			$skipped = [];

			foreach($changes as $change) {

				['eVariety' => $eVariety, 'ePlantVariety' => $ePlantVariety] = $change;

				if(
					$cVarietyLocked->offsetExists($eVariety['id']) === FALSE or
					self::isChanged($eVariety, $cVarietyLocked[$eVariety['id']])
				) {
					$skipped[] = $change;
					continue;
				}

				self::writeReference($cVarietyLocked[$eVariety['id']], $ePlantVariety);

			}

			return $skipped;

		});

	}

	private static function writeReference(Variety $eVariety, \reference\PlantVariety $ePlantVariety): void {

		$eVariety['fqn'] = $ePlantVariety->empty() ? NULL : $ePlantVariety['fqn'];
		$eVariety['reference'] = $ePlantVariety;

		VarietyLib::update($eVariety, ['fqn', 'reference']);

		// VarietyLib::update() ne recopie l'avis que lorsqu'il change ou que la variété est renommée
		if($eVariety['ratingStatus'] === Variety::RATED) {
			VarietyLib::synchronizeRating($eVariety);
		}

	}

	/**
	 * Une variété renommée vers un nom inconnu garde une référence vide : seuls son nom, son espèce et son code disent
	 * que ce qui avait été conclu ne vaut plus.
	 */
	private static function isChanged(Variety $eVarietyBefore, Variety $eVariety): bool {

		return (
			$eVariety['name'] !== $eVarietyBefore['name'] or
			$eVariety['oepp'] !== $eVarietyBefore['oepp'] or
			$eVariety['plant']->is($eVarietyBefore['plant']) === FALSE or
			$eVariety['reference']->is($eVarietyBefore['reference']) === FALSE
		);

	}

	/**
	 * La variété de référence que désigne un nom saisi (`variety`, NULL quand on renonce), et la prise qui a conclu ou la
	 * raison du refus (`rule`). `closest` et `blocking` disent, sur un refus, la variété la plus proche et les mots en trop.
	 *
	 * Deux prises, de la plus sure à la plus lâche : la clé stricte du nom sans ses annotations (« Téton de Vénus
	 * (premium) »), puis la graphie dont tous les mots sont dans le nom (« cindel tomate » contient « Cindel »).
	 */
	public static function match(string $name, array $reference): array {

		$key = \reference\PlantVarietyNameLib::getSearchKey(self::strip($name));

		// Un nom sans lettre latine ni chiffre a une clé vide, la même pour tous
		$varieties = ($key === '') ? [] : ($reference['byKey'][$key] ?? []);

		if(count($varieties) === 1) {
			return ['variety' => array_key_first($varieties), 'rule' => self::RULE_KEY, 'closest' => NULL, 'blocking' => []];
		}

		return self::matchByWords(VarietyVocabularyLib::getWords($name), $reference);

	}

	/**
	 * Retire d'un nom ce qui l'annote sans le nommer : le commentaire entre parenthèses, le calibre, la ponctuation de queue.
	 */
	private static function strip(string $name): string {

		$name = preg_replace('/\([^)]*\)/', ' ', $name);
		$name = preg_replace('/\d+\s*[-\/x]\s*\d+/', ' ', $name);
		$name = preg_replace('/[+*#]+/', ' ', $name);

		return trim(preg_replace('/\s+/', ' ', $name));

	}

	/**
	 * La plus longue graphie contenue dans le nom l'emporte : « Tétons de Vénus Jaune » avant « Tétons de Vénus ». À égalité
	 * entre deux variétés, le nom en énumère plusieurs et n'en désigne aucune. Les mots restants doivent tous être neutres :
	 * un mot inconnu peut être celui qui distingue.
	 */
	private static function matchByWords(array $words, array $reference): array {

		$refuse = fn(string $rule, ?int $closest = NULL, array $blocking = []): array => [
			'variety' => NULL, 'rule' => $rule, 'closest' => $closest, 'blocking' => $blocking,
		];

		// Par variété, sa plus longue graphie contenue dans le nom. Entre deux aussi longues, celle qui laisse le moins de mots
		// en trop, puis la première dans l'ordre alphabétique : le résultat ne dépend pas de l'ordre des lignes en base
		$matches = [];

		foreach(self::getContained($words, $reference) as [$graphy, $varietyId]) {

			if(
				isset($matches[$varietyId]) === FALSE or
				self::getRank($words, $graphy, $reference['neutral']) < self::getRank($words, $matches[$varietyId], $reference['neutral'])
			) {
				$matches[$varietyId] = $graphy;
			}

		}

		if($matches === []) {
			return $refuse(self::REFUSED_UNKNOWN);
		}

		$longest = max(array_map(count(...), $matches));
		$candidates = array_filter($matches, fn(array $graphy) => count($graphy) === $longest);

		if(count($candidates) > 1) {
			return $refuse(self::REFUSED_SEVERAL);
		}

		$varietyId = array_key_first($candidates);

		if(self::hasOtherVariety($matches, $candidates[$varietyId])) {
			return $refuse(self::REFUSED_OTHER, $varietyId);
		}

		$blocking = self::getBlocking($words, $candidates[$varietyId], $reference['neutral']);

		if($blocking !== []) {
			return $refuse(self::REFUSED_WORDS, $varietyId, $blocking);
		}

		return ['variety' => $varietyId, 'rule' => self::RULE_GRAPHY, 'closest' => NULL, 'blocking' => []];

	}

	/** Les graphies dont tous les mots sont dans le nom. */
	private static function getContained(array $words, array $reference): array {

		$positions = [];

		foreach($words as $word) {
			$positions += array_fill_keys($reference['index'][$word] ?? [], TRUE);
		}

		return array_filter(
			array_intersect_key($reference['graphies'], $positions),
			fn(array $graphy) => array_diff($graphy[0], $words) === []
		);

	}

	private static function getRank(array $words, array $graphy, array $neutral): array {
		return [-count($graphy), count(self::getBlocking($words, $graphy, $neutral)), implode(' ', $graphy)];
	}

	/** Les mots du nom que ni la graphie ni l'espèce n'expliquent. */
	private static function getBlocking(array $words, array $graphy, array $neutral): array {

		return array_values(array_filter(
			array_diff($words, $graphy),
			fn(string $word) => VarietyVocabularyLib::isNeutral($word, $neutral) === FALSE
		));

	}

	/**
	 * Une seconde variété est nommée à côté de celle qui l'emporte. C'est le recouvrement qui le dit, pas la longueur : « Ace »
	 * et « ACE 55 » partagent un mot et désignent la même semence à un raffinement près, « Atsuko » et « Sat 36 » n'en
	 * partagent aucun et « Pet sai Atsuko Sat 36 » énumère deux semences.
	 */
	private static function hasOtherVariety(array $matches, array $winner): bool {

		// La gagnante partage ses propres mots : elle ne compte jamais comme une autre
		foreach($matches as $graphy) {

			if(array_intersect($graphy, $winner) === []) {
				return TRUE;
			}

		}

		return FALSE;

	}

	/**
	 * Les réunions que décrivent les lignes `fusion` du journal, par fqn de la fiche abandonnée :
	 *
	 *   fusions   `ePlantVarietyBefore`, la fiche abandonnée, vide une fois supprimée, et `ePlantVariety`, la fiche gardée
	 *   refused   la raison du refus : rien ne se joue tant qu'il en reste un
	 *
	 * Deux espèces ne se réunissent jamais (décidé le 2026-12-27). Le code du ministère, celui de l'espèce compris, ne change
	 * pas non plus : la dénomination des cultures au registre des traitements changerait.
	 *
	 * Une ligne du journal qui pose la fiche abandonnée, ou un nom sous elle, déferait la réunion au passage suivant : elle se
	 * retire ou se tourne vers la fiche gardée. Ses mots, eux, ne se posent plus (`VarietyJournalLib::getPendingTags()`).
	 */
	public static function getFusions(array $journal): array {

		$targets = [];
		$named = [];

		foreach($journal as [$operation, $plantFqn, $varietyFqn, $targetFqn]) {

			if($operation === VarietyJournalLib::FUSION) {
				$targets[$varietyFqn][$targetFqn] = $plantFqn;
			} else if($operation !== VarietyJournalLib::MOTS) {
				$named[$varietyFqn] = TRUE;
			}

		}

		$fqns = array_merge(array_keys($targets), ...array_map(array_keys(...), array_values($targets)));

		$cPlantVariety = \reference\PlantVariety::model()
			->select(['id', 'fqn', 'name', 'tags', 'oepp', 'structures', 'createdAt', 'plant' => ['fqn', 'name', 'oepp']])
			->whereFqn('IN', array_unique($fqns))
			->getCollection(index: 'fqn');

		$fusions = ['fusions' => [], 'refused' => []];

		foreach($targets as $varietyFqn => $plants) {

			$targetFqn = array_key_first($plants);

			$ePlantVarietyBefore = $cPlantVariety[$varietyFqn] ?? new \reference\PlantVariety();
			$ePlantVariety = $cPlantVariety[$targetFqn] ?? new \reference\PlantVariety();

			if(count($plants) > 1) {
				$refused = self::FUSION_SEVERAL;
			} else if(isset($targets[$targetFqn])) {
				$refused = self::FUSION_CHAINED;
			} else if(isset($named[$varietyFqn])) {
				$refused = self::FUSION_NAMED;
			} else {
				$refused = self::getFusionRefused($plants[$targetFqn], $ePlantVarietyBefore, $ePlantVariety);
			}

			if($refused !== NULL) {
				$fusions['refused'][$varietyFqn] = $refused;
				continue;
			}

			$fusions['fusions'][$varietyFqn] = [
				'ePlantVarietyBefore' => $ePlantVarietyBefore,
				'ePlantVariety' => $ePlantVariety,
			];

		}

		return $fusions;

	}

	private static function getFusionRefused(string $plantFqn, \reference\PlantVariety $ePlantVarietyBefore, \reference\PlantVariety $ePlantVariety): ?string {

		if($ePlantVariety->empty()) {
			return self::FUSION_ABSENT;
		}

		if(
			$ePlantVariety['plant']['fqn'] !== $plantFqn or
			($ePlantVarietyBefore->notEmpty() and $ePlantVarietyBefore['plant']['fqn'] !== $plantFqn)
		) {
			return self::FUSION_PLANT;
		}

		$getOepp = fn(\reference\PlantVariety $e): ?int => $e['oepp'] ?? $e['plant']['oepp'];

		if($ePlantVarietyBefore->notEmpty() and $getOepp($ePlantVarietyBefore) !== $getOepp($ePlantVariety)) {
			return self::FUSION_DENOMINATION;
		}

		return NULL;

	}

	/** Les réunions dont la fiche abandonnée est encore en base, par id de cette fiche. */
	private static function getFusionsById(array $fusions): array {

		$fusionsById = [];

		foreach($fusions as $fusion) {

			if($fusion['ePlantVarietyBefore']->notEmpty()) {
				$fusionsById[$fusion['ePlantVarietyBefore']['id']] = $fusion;
			}

		}

		return $fusionsById;

	}

	/**
	 * Ce qui cite encore une fiche abandonnée dans la base commune, sans rien écrire :
	 *
	 *   names        ses graphies, `ePlantVariety` vide quand la fiche gardée a déjà la même
	 *   trials       les variétés d'essai, `ePlantVariety` vide quand l'essai porte déjà la fiche gardée
	 *   ratings      les votes
	 *   structures   les fiches abandonnées qui comptent encore des structures, que l'ouverture du champ propose
	 *
	 * Les trois premières listes portent `e`, `ePlantVarietyBefore`, la fiche abandonnée, et `ePlantVariety`, celle qui la remplace.
	 */
	public static function getFusionCitations(array $fusions, bool $lock = FALSE): array {

		$fusionsById = self::getFusionsById($fusions);
		$ids = array_keys($fusionsById);
		$idsAll = array_merge($ids, array_map(fn(array $fusion) => $fusion['ePlantVariety']['id'], array_values($fusionsById)));
		$options = $lock ? ['for-update' => TRUE] : [];

		$cPlantVarietyName = \reference\PlantVarietyName::model()
			->select(['id', 'name', 'variety'])
			->options($options)
			->whereVariety('IN', $idsAll)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$cVarietyTrial = \trial\Variety::model()
			->select(['id', 'trial', 'reference'])
			->options($options)
			->whereReference('IN', $idsAll)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$cVarietyRating = \aggregate\VarietyRating::model()
			->select(['id', 'reference'])
			->options($options)
			->whereReference('IN', $ids)
			->getCollection();

		$cPlantVariety = \reference\PlantVariety::model()
			->select(['id', 'structures'])
			->options($options)
			->whereId('IN', $ids)
			->whereStructures('>', 0)
			->getCollection();

		return [
			'names' => self::getMoves($cPlantVarietyName, 'variety', $fusionsById, fn(\reference\PlantVarietyName $e) => $e['name']),
			'trials' => self::getMoves($cVarietyTrial, 'reference', $fusionsById, fn(\trial\Variety $e) => (string)$e['trial']['id']),
			'ratings' => self::getMoves($cVarietyRating, 'reference', $fusionsById, fn(\aggregate\VarietyRating $e) => (string)$e['id']),
			'structures' => $cPlantVariety,
		];

	}

	/**
	 * Les éléments qui citent une fiche abandonnée dans `$property`, et la fiche gardée que chacun citera, vide quand un
	 * autre élément de même `$getKey` la cite déjà.
	 */
	private static function getMoves(\Collection $c, string $property, array $fusionsById, \Closure $getKey): array {

		$known = [];
		$moved = [];

		foreach($c as $e) {

			if(isset($fusionsById[$e[$property]['id']])) {
				$moved[] = $e;
			} else {
				$known[$e[$property]['id'].' '.$getKey($e)] = TRUE;
			}

		}

		$moves = [];

		foreach($moved as $e) {

			['ePlantVarietyBefore' => $ePlantVarietyBefore, 'ePlantVariety' => $ePlantVariety] = $fusionsById[$e[$property]['id']];
			$key = $ePlantVariety['id'].' '.$getKey($e);

			$moves[] = [
				'e' => $e,
				'ePlantVarietyBefore' => $ePlantVarietyBefore,
				'ePlantVariety' => isset($known[$key]) ? new \reference\PlantVariety() : $ePlantVariety,
			];

			$known[$key] = TRUE;

		}

		return $moves;

	}

	/** Ce qui retient la suppression : le compte de structures d'une fiche se refait chaque nuit et ne la cite pas. */
	public static function countCitations(array $citations): int {
		return count($citations['names']) + count($citations['trials']) + count($citations['ratings']);
	}

	/**
	 * Fait passer sous les fiches gardées ce que rend `getFusionCitations()`, relu sous verrou, et le donne à `$announce`
	 * avant de l'écrire. Une saisie faite ensuite trouve déjà la fiche gardée, donc cette écriture passe avant celles des
	 * structures.
	 */
	public static function mergeCitations(array $fusions, \Closure $announce): void {

		self::transact(function() use($fusions, $announce) {

			$citations = self::getFusionCitations($fusions, lock: TRUE);

			$announce($citations);

			foreach($citations['names'] as ['e' => $ePlantVarietyName, 'ePlantVariety' => $ePlantVariety]) {

				if($ePlantVariety->empty()) {
					\reference\PlantVarietyNameLib::delete($ePlantVarietyName);
				} else {
					$ePlantVarietyName['variety'] = $ePlantVariety;
					\reference\PlantVarietyNameLib::update($ePlantVarietyName, ['variety']);
				}

			}

			foreach($citations['trials'] as ['e' => $eVarietyTrial, 'ePlantVariety' => $ePlantVariety]) {
				$eVarietyTrial['reference'] = $ePlantVariety;
				\trial\VarietyLib::update($eVarietyTrial, ['reference']);
			}

			foreach($citations['ratings'] as ['e' => $eVarietyRating, 'ePlantVariety' => $ePlantVariety]) {
				$eVarietyRating['reference'] = $ePlantVariety;
				\aggregate\VarietyRatingLib::update($eVarietyRating, ['reference']);
			}

			foreach($citations['structures'] as $ePlantVariety) {
				$ePlantVariety['structures'] = 0;
				\reference\PlantVarietyLib::update($ePlantVariety, ['structures']);
			}

		});

	}

	/**
	 * Les variétés d'une structure, connectée par l'appelant, qui citent encore une fiche abandonnée : `eVariety`, et
	 * `ePlantVariety`, la fiche qu'elle citera.
	 *
	 * Le fqn se cherche aussi : une variété rattachée juste avant la suppression de la fiche ne se retrouve plus que par lui.
	 * Plus rien ne dit alors l'espèce ni le code de cette fiche : la variété perd sa référence, `ePlantVariety` vide, si la
	 * fiche gardée n'est pas de son espèce ou change sa dénomination au registre.
	 */
	public static function getFusionVarieties(\structure\Structure $eStructure, array $fusions, bool $lock = FALSE): array {

		$ids = array_keys(self::getFusionsById($fusions));

		$cVariety = Variety::model()
			->select(['id', 'structure', 'name', 'fqn', 'oepp', 'ratingStatus', 'plant' => ['reference'], 'reference' => ['fqn']])
			->options($lock ? ['for-update' => TRUE] : [])
			->whereStructure($eStructure)
			->or(
				fn() => $this->whereReference('IN', $ids),
				fn() => $this->whereFqn('IN', array_keys($fusions)),
			)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$varieties = [];

		foreach($cVariety as $eVariety) {

			// Une référence en base passe avant le fqn. Celle d'une fiche supprimée ne porte plus que son id
			if($eVariety['reference']->notEmpty() and $eVariety['reference']->offsetExists('fqn')) {

				$ePlantVariety = $fusions[$eVariety['reference']['fqn']]['ePlantVariety'] ?? $eVariety['reference'];

			} else {

				$ePlantVariety = $fusions[$eVariety['fqn']]['ePlantVariety'];

				if(
					$eVariety['plant']['reference']->is($ePlantVariety['plant']) === FALSE or
					self::changesDenomination($eVariety, $ePlantVariety, $ePlantVariety['plant'])
				) {
					$ePlantVariety = new \reference\PlantVariety();
				}

			}

			$varieties[] = [
				'eVariety' => $eVariety,
				'ePlantVariety' => $ePlantVariety,
			];

		}

		return $varieties;

	}

	/**
	 * Fait passer sous les fiches gardées ce que rend `getFusionVarieties()`, relu sous verrou, et le donne à `$announce`
	 * avant de l'écrire, votes compris, dans une transaction par structure.
	 */
	public static function mergeVarieties(\structure\Structure $eStructure, array $fusions, \Closure $announce): void {

		if(self::getFusionVarieties($eStructure, $fusions) === []) {
			return;
		}

		self::transact(function() use($eStructure, $fusions, $announce) {

			$varieties = self::getFusionVarieties($eStructure, $fusions, lock: TRUE);

			$announce($varieties);

			foreach($varieties as ['eVariety' => $eVariety, 'ePlantVariety' => $ePlantVariety]) {
				self::writeReference($eVariety, $ePlantVariety);
			}

		});

	}

	/**
	 * Supprime les fiches abandonnées encore en base, ou aucune et rend FALSE si la base commune en cite encore une.
	 * L'appelant a vérifié que les structures n'en citent plus.
	 */
	public static function deleteAbandoned(array $fusions): bool {

		return self::transact(function() use($fusions) {

			if(self::countCitations(self::getFusionCitations($fusions, lock: TRUE)) > 0) {
				return FALSE;
			}

			foreach($fusions as ['ePlantVarietyBefore' => $ePlantVarietyBefore]) {

				if($ePlantVarietyBefore->notEmpty()) {
					\reference\PlantVarietyLib::delete($ePlantVarietyBefore);
				}

			}

			return TRUE;

		});

	}

	/**
	 * Une panne annule tout ce que `$write` a écrit, et remonte à l'appelant. Une transaction tient sur toutes les bases du
	 * serveur : le modèle qui l'ouvre est celui de la base commune, seule ouverte quand aucune structure n'est connectée.
	 */
	private static function transact(\Closure $write): mixed {

		\reference\PlantVariety::model()->beginTransaction();

		try {
			$result = $write();
		} catch(\Throwable $e) {

			\reference\PlantVariety::model()->rollBack();

			throw $e;

		}

		\reference\PlantVariety::model()->commit();

		return $result;

	}

}
?>
