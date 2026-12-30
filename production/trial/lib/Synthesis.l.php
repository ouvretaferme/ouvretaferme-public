<?php
namespace trial;

/**
 * La synthèse d'un essai : pour chaque critère et chaque variété, combien de participants ont
 * répondu, combien n'ont pas cultivé la variété, et ce que leurs réponses donnent selon le type du
 * critère. Aucune table : tout se lit des valeurs, des photos et des variétés non cultivées, en un
 * nombre de requêtes qui ne dépend pas de la taille de l'essai.
 *
 * Une case vide n'est jamais un zéro : une variété sans réponse n'a pas d'agrégat, et se
 * range après les autres quel que soit le tri.
 */
class SynthesisLib {

	/**
	 * Les variétés, les critères et les participants de l'essai. Chaque critère porte `results`, un
	 * agrégat par variété (`getResult()`), l'essai où en sont les saisies (`fillProgress()`), et chaque variété
	 * `given` et `expected`, les réponses données et attendues de ceux qui la cultivent, et `grown`, `FALSE` quand tous
	 * les participants ont dit ne pas la cultiver.
	 *
	 * @return array{0: \Collection, 1: \Collection, 2: \Collection}
	 */
	public static function getByTrial(Trial $eTrial): array {

		$cVariety = VarietyLib::getByTrial($eTrial);
		$cCriterion = CriterionLib::getByTrial($eTrial);
		$cParticipant = ParticipantLib::getParticipating($eTrial);

		[$answers, $notGrown] = self::getAnswers($cParticipant);

		foreach($cCriterion as $criterionId => $eCriterion) {

			$results = [];

			foreach($cVariety as $varietyId => $eVariety) {
				$results[$varietyId] = self::getResult($eCriterion, $answers[$criterionId][$varietyId] ?? [], count($notGrown[$varietyId] ?? []));
			}

			$eCriterion['results'] = $results;
			$eCriterion['axis'] = self::getAxis($eCriterion);

		}

		foreach($cVariety as $varietyId => $eVariety) {

			$given = 0;

			foreach($cCriterion as $eCriterion) {
				$given += $eCriterion['results'][$varietyId]['answered'];
			}

			$participantsNotGrown = count($notGrown[$varietyId] ?? []);

			$eVariety['given'] = $given;
			$eVariety['expected'] = ($cParticipant->count() - $participantsNotGrown) * $cCriterion->count();
			$eVariety['grown'] = ($participantsNotGrown === 0 or $participantsNotGrown < $cParticipant->count());

		}

		self::fillProgress($eTrial, $cParticipant);

		return [$cVariety, $cCriterion, $cParticipant];

	}

	// Combien de participants ont terminé, ont commencé sans terminer et n'ont pas commencé.
	private static function fillProgress(Trial $eTrial, \Collection $cParticipant): void {

		$eTrial['participantsFinished'] = $cParticipant->find(fn(Participant $eParticipant) => $eParticipant->isFinished())->count();
		$eTrial['participantsStarted'] = $cParticipant->find(fn(Participant $eParticipant) => $eParticipant->isStarted() and $eParticipant->isFinished() === FALSE)->count();
		$eTrial['participantsWaiting'] = $cParticipant->count() - $eTrial['participantsFinished'] - $eTrial['participantsStarted'];

	}

	/**
	 * Les observations de l'essai, par participant : chacun porte `observations`, ses cases rangées par
	 * variété puis par critère dans l'ordre de l'essai, et `observationsCount`, le nombre de ces cases.
	 * Une case est une observation quand elle porte une remarque, une réponse à un critère texte ou au
	 * moins une photo (`isObservation()`). L'essai porte où en sont les saisies (`fillProgress()`).
	 *
	 * @return array{0: \Collection, 1: \Collection, 2: \Collection}
	 */
	public static function getByParticipant(Trial $eTrial): array {

		$cVariety = VarietyLib::getByTrial($eTrial);
		$cCriterion = CriterionLib::getByTrial($eTrial);
		$cParticipant = ParticipantLib::getParticipating($eTrial);

		$answers = self::getCells($cParticipant);

		foreach($cParticipant as $participantId => $eParticipant) {

			$observations = [];
			$count = 0;

			foreach($cVariety as $varietyId => $eVariety) {

				foreach($cCriterion as $criterionId => $eCriterion) {

					$cell = $answers[$criterionId][$varietyId][$participantId] ?? NULL;

					if($cell === NULL or self::isObservation($eCriterion, $cell['eValue'], $cell['cPhoto']) === FALSE) {
						continue;
					}

					$observations[$varietyId][$criterionId] = $cell + [
						'answer' => self::getAnswer($eCriterion, $cell['eValue'], $cell['cPhoto']),
					];

					$count++;

				}

			}

			$eParticipant['observations'] = $observations;
			$eParticipant['observationsCount'] = $count;

		}

		self::fillProgress($eTrial, $cParticipant);

		return [$cVariety, $cCriterion, $cParticipant];

	}

	// Une note, un nombre ou une date seuls ne disent rien de plus que la synthèse : ce que le participant a écrit ou photographié, si.
	private static function isObservation(Criterion $eCriterion, Value $eValue, \Collection $cPhoto): bool {

		return (
			$cPhoto->notEmpty() or
			(
				$eValue->notEmpty() and
				(
					$eValue['note'] !== NULL or
					($eCriterion['type'] === Criterion::TEXT and $eValue['text'] !== NULL)
				)
			)
		);

	}

	/**
	 * Les réponses des participants, par critère, variété et participant (`getCells()`), et les
	 * variétés non cultivées, par variété et participant.
	 *
	 * @return array{0: array, 1: array}
	 */
	private static function getAnswers(\Collection $cParticipant): array {

		$answers = self::getCells($cParticipant);
		$notGrown = [];

		if($cParticipant->empty()) {
			return [$answers, $notGrown];
		}

		$cParticipantVariety = ParticipantVariety::model()
			->select(['participant', 'variety'])
			->whereParticipant('IN', $cParticipant->getIds())
			->whereNotGrown(TRUE)
			->getCollection();

		foreach($cParticipantVariety as $eParticipantVariety) {
			$notGrown[$eParticipantVariety['variety']['id']][$eParticipantVariety['participant']['id']] = TRUE;
		}

		return [$answers, $notGrown];

	}

	/**
	 * Les cases des participants, par critère, variété et participant : la valeur (`eValue`, vide
	 * quand seules des photos ont été posées) et ses photos (`cPhoto`).
	 */
	private static function getCells(\Collection $cParticipant): array {

		$answers = [];

		if($cParticipant->empty()) {
			return $answers;
		}

		$participants = $cParticipant->getIds();

		$cValue = Value::model()
			->select(Value::getSelection())
			->whereParticipant('IN', $participants)
			->getCollection();

		foreach($cValue as $eValue) {
			$answers[$eValue['criterion']['id']][$eValue['variety']['id']][$eValue['participant']['id']] = [
				'eValue' => $eValue,
				'cPhoto' => new \Collection(),
			];
		}

		$cPhoto = Photo::model()
			->select(['id', 'participant', 'variety', 'criterion', 'hash', 'caption', 'takenAt'])
			->whereParticipant('IN', $participants)
			->sort(['takenAt' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

		foreach($cPhoto as $ePhoto) {

			$criterionId = $ePhoto['criterion']['id'];
			$varietyId = $ePhoto['variety']['id'];
			$participantId = $ePhoto['participant']['id'];

			$answers[$criterionId][$varietyId][$participantId] ??= [
				'eValue' => new Value(),
				'cPhoto' => new \Collection(),
			];

			$answers[$criterionId][$varietyId][$participantId]['cPhoto'][$ePhoto['id']] = $ePhoto;

		}

		return $answers;

	}

	/**
	 * La réponse d'un participant sur une case, dans le type du critère, ou NULL s'il n'en a pas
	 * donné : une remarque seule n'est pas une réponse.
	 */
	public static function getAnswer(Criterion $eCriterion, Value $eValue, \Collection $cPhoto): mixed {

		if($eCriterion['type'] === Criterion::PHOTO) {
			return $cPhoto->empty() ? NULL : $cPhoto;
		}

		if($eValue->empty()) {
			return NULL;
		}

		return match($eCriterion['type']) {
			Criterion::RATING, Criterion::SYMPTOM => $eValue['rating'],
			Criterion::NUMBER => $eValue['number'],
			Criterion::YIELD => $eValue->getYield(),
			Criterion::DATE => $eValue['date'],
			Criterion::BOOLEAN => $eValue['boolean'],
			Criterion::TEXT => $eValue['text'],
			Criterion::CHOICE_SINGLE, Criterion::CHOICE_MULTIPLE => $eValue['cValueChoice']->empty() ? NULL : $eValue['cValueChoice'],
		};

	}

	/**
	 * L'agrégat d'une variété sur un critère. `answered` compte les participants qui ont répondu,
	 * `participants` porte leurs identifiants, `notGrown` compte ceux qui n'ont pas cultivé la variété, et
	 * `value` est ce sur quoi la ligne se trie, NULL sans réponse : la moyenne d'une note, d'un nombre ou d'un rendement, la date médiane, la part
	 * de oui, le compte du choix le plus cité.
	 */
	private static function getResult(Criterion $eCriterion, array $answers, int $notGrown): array {

		$list = self::getGiven($eCriterion, $answers);

		$result = [
			'answered' => count($list),
			'participants' => array_keys($list),
			'notGrown' => $notGrown,
			'value' => NULL,
		];

		if($list === []) {
			return $result;
		}

		switch($eCriterion['type']) {

			case Criterion::RATING :
			case Criterion::SYMPTOM :

				$distribution = array_fill(1, 5, 0);

				foreach($list as $rating) {
					$distribution[$rating]++;
				}

				$result['value'] = array_sum($list) / count($list);
				$result['distribution'] = $distribution;
				$result['distributionMax'] = max($distribution);
				break;

			case Criterion::NUMBER :
			case Criterion::YIELD :
				$result['value'] = array_sum($list) / count($list);
				$result['values'] = array_values(array_map(floatval(...), $list));
				break;

			case Criterion::DATE :

				$dates = array_values($list);
				sort($dates);

				$result['value'] = $dates[intdiv(count($dates) - 1, 2)];
				$result['first'] = $dates[0];
				$result['last'] = $dates[count($dates) - 1];
				break;

			case Criterion::BOOLEAN :
				$result['value'] = count(array_filter($list)) / count($list);
				break;

			case Criterion::CHOICE_SINGLE :
			case Criterion::CHOICE_MULTIPLE :

				// À égalité, les choix gardent l'ordre du critère : celui des réponses suit les participants.
				$choices = array_fill_keys($eCriterion['cCriterionChoice']->getIds(), 0);

				foreach($list as $cValueChoice) {
					foreach($cValueChoice as $eValueChoice) {
						$choices[$eValueChoice['choice']['id']]++;
					}
				}

				$choices = array_filter($choices);
				arsort($choices);

				$result['value'] = reset($choices);
				$result['choices'] = $choices;
				break;

			case Criterion::TEXT :
				$result['texts'] = $list;
				break;

			case Criterion::PHOTO :
				$result['photos'] = $list;
				break;

		}

		return $result;

	}

	/**
	 * Les réponses données sur une case, par participant.
	 */
	private static function getGiven(Criterion $eCriterion, array $answers): array {

		$given = [];

		foreach($answers as $participantId => ['eValue' => $eValue, 'cPhoto' => $cPhoto]) {

			$answer = self::getAnswer($eCriterion, $eValue, $cPhoto);

			if($answer !== NULL) {
				$given[$participantId] = $answer;
			}

		}

		return $given;

	}

	/**
	 * Ce qu'un participant lit d'un essai clôturé (`Participant::assertResults()`) : sur chaque critère, `results`,
	 * par variété, et `sorted`, les variétés dans l'ordre de l'écran.
	 * - `answer`, sa propre réponse, et `notGrown`, s'il n'a pas cultivé la variété ;
	 * - `value`, la moyenne, la date médiane ou la part de oui, et pour un choix `choices`, les plus cités à
	 *   égalité, à partir de `TrialSetting::FLOOR` fermes qui ont répondu sur cette case. NULL et vide sinon.
	 *
	 * Rien d'autre ne sort d'ici : un effectif, un minimum, un maximum, un point ou un rang dirait la réponse
	 * d'une ferme, ou combien ont répondu sous le seuil. Le tri se fait donc après le masquage, et un choix
	 * garde l'ordre de l'essai, son compte n'étant pas montré. Un critère texte ou photo n'a pas de moyenne.
	 *
	 * @return array{0: \Collection, 1: \Collection} les variétés et les critères
	 */
	public static function getForParticipant(Participant $eParticipant): array {

		$eParticipant->expects(['trial']);

		$cVariety = VarietyLib::getByTrial($eParticipant['trial']);
		$cCriterion = CriterionLib::getByTrial($eParticipant['trial'])->find(fn(Criterion $e) => in_array($e['type'], [Criterion::TEXT, Criterion::PHOTO], TRUE) === FALSE);
		$cParticipant = ParticipantLib::getParticipating($eParticipant['trial']);

		[$answers, $notGrown] = self::getAnswers($cParticipant);

		$farms = self::getFarms($cParticipant);

		foreach($cCriterion as $criterionId => $eCriterion) {

			$isChoice = in_array($eCriterion['type'], [Criterion::CHOICE_SINGLE, Criterion::CHOICE_MULTIPLE], TRUE);

			$results = [];
			$keys = [];

			foreach($cVariety as $varietyId => $eVariety) {

				$cells = $answers[$criterionId][$varietyId] ?? [];
				$given = self::getGiven($eCriterion, $cells);

				$results[$varietyId] = [
					'answer' => $given[$eParticipant['id']] ?? NULL,
					'notGrown' => isset($notGrown[$varietyId][$eParticipant['id']]),
					'value' => NULL,
					'choices' => [],
				];

				if(self::countFarms($farms, array_keys($given)) >= TrialSetting::FLOOR) {

					$result = self::getResult($eCriterion, $cells, 0);

					if($isChoice) {
						$results[$varietyId]['choices'] = array_keys($result['choices'], $result['value'], TRUE);
					} else {
						$results[$varietyId]['value'] = $result['value'];
					}

				}

				$keys[$varietyId] = $results[$varietyId]['value'];

			}

			$eCriterion['results'] = $results;
			$eCriterion['sorted'] = self::sortKeys($keys, self::splitSort(self::getDefaultSort($eCriterion))[1], $cVariety->getIds());

		}

		return [$cVariety, $cCriterion];

	}

	/**
	 * Ce que le public lit d'un essai publié (`Trial::acceptPublicRead()`) : l'agrégat de l'équipe (`getByTrial()`), sans
	 * les critères texte et photo, qui ne sortent pas du groupe. Une case où moins de `TrialSetting::FLOOR` fermes ont
	 * répondu ne garde que ses effectifs (décidé le 2026-12-23).
	 *
	 * L'axe se refait après le masquage : sa dernière graduation dirait sinon la plus haute des réponses retirées. Le
	 * tri de l'appelant porte de même sur ce qui sort d'ici.
	 *
	 * @return array{0: \Collection, 1: \Collection, 2: \Collection}
	 */
	public static function getForPublic(Trial $eTrial): array {

		[$cVariety, $cCriterion, $cParticipant] = self::getByTrial($eTrial);

		$cCriterion = $cCriterion->find(fn(Criterion $eCriterion) => in_array($eCriterion['type'], [Criterion::TEXT, Criterion::PHOTO], TRUE) === FALSE);

		$farms = self::getFarms($cParticipant);

		foreach($cCriterion as $eCriterion) {

			$results = [];

			foreach($eCriterion['results'] as $varietyId => $result) {

				if(self::countFarms($farms, $result['participants']) >= TrialSetting::FLOOR) {
					$results[$varietyId] = $result;
				} else {
					$results[$varietyId] = [
						'answered' => $result['answered'],
						'notGrown' => $result['notGrown'],
						'value' => NULL,
					];
				}

			}

			$eCriterion['results'] = $results;
			$eCriterion['axis'] = self::getAxis($eCriterion);

		}

		return [$cVariety, $cCriterion, $cParticipant];

	}

	private static function countFarms(array $farms, array $participants): int {
		return count(array_unique(array_intersect_key($farms, array_flip($participants))));
	}

	/**
	 * La ferme que chaque participant représente, pour compter les fermes et non les comptes : deux participants
	 * membres d'une même ferme n'en valent qu'une, de proche en proche (`MemberLib::groupByUser()`). Une adhésion
	 * quittée relie encore deux associés. Le groupe lui-même ne compte pas, tous en étant membres. Un participant
	 * membre d'aucune ferme en vaut une, sous l'opposé de l'identifiant de son compte.
	 *
	 * @return array<int, int>
	 */
	private static function getFarms(\Collection $cParticipant): array {

		if($cParticipant->empty()) {
			return [];
		}

		// Les adhésions des seuls participants, bornées par `m1.user`, dont rien ne sort qu'un compte comparé au seuil.
		$cMember = \structure\Member::model()
			->select(['user', 'structure'])
			->join(\structure\Structure::model(), 'm1.structure = m2.id')
			->where('m1.user', 'IN', $cParticipant->getColumnCollection('user')->getIds())
			->where('m2.type', \structure\Structure::PRODUCER)
			->getCollection();

		$structuresByUser = [];

		foreach($cMember as $eMember) {
			$structuresByUser[$eMember['user']['id']][] = $eMember['structure']['id'];
		}

		$groups = \structure\MemberLib::groupByUser(array_values(array_unique(array_merge([], ...array_values($structuresByUser)))), $structuresByUser);

		$farms = [];

		foreach($cParticipant as $participantId => $eParticipant) {

			$userId = $eParticipant['user']['id'];

			$farms[$participantId] = isset($structuresByUser[$userId]) ? $groups[$structuresByUser[$userId][0]] : -$userId;

		}

		return $farms;

	}

	/**
	 * L'axe d'un nombre ou d'un rendement, partagé par toutes les variétés du critère : de zéro, ou de
	 * la plus basse réponse quand elle est négative, à un maximum rond, en cinq pas au plus.
	 * Chaque variété y reçoit la position de sa plage, de sa moyenne et de ses réponses, en
	 * pourcentage de la largeur ; plusieurs réponses égales ne font qu'un point, qui porte leur nombre.
	 */
	private static function getAxis(Criterion $eCriterion): array {

		if(in_array($eCriterion['type'], [Criterion::NUMBER, Criterion::YIELD], TRUE) === FALSE) {
			return [];
		}

		$values = [];

		foreach($eCriterion['results'] as $result) {
			if($result['value'] !== NULL) {
				$values = array_merge($values, $result['values']);
			}
		}

		if($values === []) {
			return [];
		}

		$low = min(0, min($values));
		$high = max(0, max($values));

		$step = 1000;

		foreach([0.01, 0.02, 0.05, 0.1, 0.2, 0.25, 0.5, 1, 2, 5, 10, 20, 25, 50, 100, 200, 250, 500, 1000] as $candidate) {

			if(($high - $low) / $candidate <= 5) {
				$step = $candidate;
				break;
			}

		}

		// Un pas plus grand que 1000 garde cinq graduations au plus : la plage se divise d'elle-même.
		if(($high - $low) / $step > 5) {
			$step = ($high - $low) / 5;
		}

		$from = floor($low / $step) * $step;
		$to = max(ceil($high / $step) * $step, $from + $step);

		$marks = [];

		for($mark = $from; $mark <= $to + $step / 2; $mark += $step) {
			$marks[] = round($mark, 2);
		}

		$at = fn(float $value) => round((0.5 + ($value - $from) / $step) / count($marks) * 100, 2);

		$positions = [];

		foreach($eCriterion['results'] as $varietyId => $result) {

			if($result['value'] === NULL) {
				continue;
			}

			$dots = [];

			foreach(array_count_values(array_map(fn(float $value) => (string)$value, $result['values'])) as $value => $count) {
				$dots[] = [$at((float)$value), $count];
			}

			$positions[$varietyId] = [
				'from' => $at(min($result['values'])),
				'to' => $at(max($result['values'])),
				'marker' => $at($result['value']),
				'dots' => $dots,
			];

		}

		return [
			'marks' => $marks,
			'decimals' => ($step < 1) ? 2 : 0,
			'positions' => $positions,
		];

	}

	/**
	 * Le tri d'une section : `variety` par nom, `value` sur ce que la ligne résume, `answered` sur les
	 * répondants. Une variété sans réponse va à la fin, dans les deux sens.
	 */
	public static function getSorts(Criterion $eCriterion): array {

		return match($eCriterion['type']) {
			Criterion::TEXT => ['variety'],
			Criterion::PHOTO => ['variety', 'answered'],
			Criterion::RATING, Criterion::SYMPTOM, Criterion::NUMBER, Criterion::YIELD, Criterion::DATE, Criterion::BOOLEAN, Criterion::CHOICE_SINGLE, Criterion::CHOICE_MULTIPLE => ['variety', 'value', 'answered'],
		};

	}

	// Du meilleur au moins bon, une date de la plus précoce à la plus tardive, et des symptômes de la
	// variété la moins touchée à la plus touchée.
	public static function getDefaultSort(Criterion $eCriterion): string {

		return match($eCriterion['type']) {
			Criterion::TEXT, Criterion::PHOTO => 'variety',
			Criterion::DATE, Criterion::SYMPTOM => 'value',
			Criterion::RATING, Criterion::NUMBER, Criterion::YIELD, Criterion::BOOLEAN, Criterion::CHOICE_SINGLE, Criterion::CHOICE_MULTIPLE => 'value-',
		};

	}

	public static function getSearch(Criterion $eCriterion, ?string $sort): \Search {

		return new \Search([], $sort)
			->validateSort(self::getSorts($eCriterion), self::getDefaultSort($eCriterion));

	}

	/**
	 * Les variétés dans l'ordre des colonnes du tableau : la meilleure note globale d'abord. Celles que moins de
	 * `TrialSetting::FLOOR` participants ont notées suivent, dans l'ordre de l'essai : une ou deux notes ne classent pas.
	 *
	 * Pour la page publique, il s'applique à ce que `getForPublic()` rend et jamais à `getByTrial()` : le rang d'une
	 * variété dont la note est masquée la dirait.
	 */
	public static function sortVarieties(\Collection $cVariety, \Collection $cCriterion): \Collection {

		$keys = array_fill_keys($cVariety->getIds(), NULL);

		foreach($cCriterion as $eCriterion) {

			if($eCriterion['overall']) {
				$keys = array_map(fn(array $result) => ($result['answered'] >= TrialSetting::FLOOR) ? $result['value'] : NULL, $eCriterion['results']);
			}

		}

		return self::orderVarieties($cVariety, self::sortKeys($keys, SORT_DESC, $cVariety->getIds()));

	}

	/**
	 * Le même ordre pour ce que rend `getForParticipant()`, qui ne dit pas combien ont répondu : celui de la note globale,
	 * déjà rangée après le masquage.
	 */
	public static function sortVarietiesForParticipant(\Collection $cVariety, \Collection $cCriterion): \Collection {

		$sorted = $cVariety->getIds();

		foreach($cCriterion as $eCriterion) {

			if($eCriterion['overall']) {
				$sorted = $eCriterion['sorted'];
			}

		}

		return self::orderVarieties($cVariety, $sorted);

	}

	private static function orderVarieties(\Collection $cVariety, array $sorted): \Collection {

		$cVarietySorted = new \Collection();

		foreach($sorted as $varietyId) {
			$cVarietySorted[$varietyId] = $cVariety[$varietyId];
		}

		return $cVarietySorted;

	}

	/**
	 * Les variétés d'une section dans l'ordre de son tri, par leurs ids. Rangées sur leur valeur, celles qui ont moins de
	 * `TrialSetting::FLOOR` réponses suivent les autres, dans les deux sens.
	 *
	 * @return list<int>
	 */
	public static function sort(Criterion $eCriterion, \Collection $cVariety, \Search $search): array {

		[$property, $direction] = self::splitSort($search->getSort());

		$keys = [];

		foreach($cVariety as $varietyId => $eVariety) {

			$result = $eCriterion['results'][$varietyId];

			$keys[$varietyId] = match($property) {
				'variety' => mb_strtolower($eVariety['name']),
				'value' => $result['value'],
				'answered' => $result['answered'],
			};

		}

		$sorted = self::sortKeys($keys, $direction, $cVariety->getIds());

		if($property !== 'value') {
			return $sorted;
		}

		// Une case masquée au public n'a plus de valeur : son nombre de réponses ne la fait pas passer devant une autre.
		$isEnough = fn(int $varietyId): bool => (
			$eCriterion['results'][$varietyId]['value'] !== NULL and
			$eCriterion['results'][$varietyId]['answered'] >= TrialSetting::FLOOR
		);

		return array_merge(
			array_values(array_filter($sorted, $isEnough)),
			array_values(array_filter($sorted, fn(int $varietyId) => $isEnough($varietyId) === FALSE))
		);

	}

	/**
	 * Le tableau : `criterion` dans l'ordre de l'essai, ou `variety-<id>`, les notes rangées sur la
	 * moyenne de cette variété, puis les autres critères dans l'ordre de l'essai : une couleur et un
	 * rang ne comparent que ce qui se mesure sur la même échelle.
	 */
	public static function getSearchTable(\Collection $cVariety, ?string $sort): \Search {

		$sorts = ['criterion'];

		foreach($cVariety->getIds() as $varietyId) {
			$sorts[] = 'variety-'.$varietyId;
		}

		return new \Search([], $sort)->validateSort($sorts, 'criterion');

	}

	/**
	 * @return list<int>
	 */
	public static function sortTable(\Collection $cCriterion, \Search $search): array {

		[$property, $direction] = self::splitSort($search->getSort());

		if($property === 'criterion') {

			$criteria = $cCriterion->getIds();

			return ($direction === SORT_DESC) ? array_reverse($criteria) : $criteria;

		}

		$varietyId = (int)substr($property, strlen('variety-'));

		$keys = [];
		$others = [];

		foreach($cCriterion as $criterionId => $eCriterion) {

			if($eCriterion['type'] === Criterion::RATING) {
				$keys[$criterionId] = $eCriterion['results'][$varietyId]['value'];
			} else {
				$others[] = $criterionId;
			}

		}

		return array_merge(self::sortKeys($keys, $direction, array_keys($keys)), $others);

	}

	/**
	 * Range les clés sur leur valeur, à égalité dans l'ordre de `$order`, les valeurs nulles à la fin.
	 *
	 * @return list<int>
	 */
	private static function sortKeys(array $keys, int $direction, array $order): array {

		$rank = array_flip($order);

		$ids = array_keys($keys);

		usort($ids, function(int $a, int $b) use($keys, $direction, $rank): int {

			if($keys[$a] === NULL or $keys[$b] === NULL) {
				return [$keys[$a] === NULL, $rank[$a]] <=> [$keys[$b] === NULL, $rank[$b]];
			}

			$compare = $keys[$a] <=> $keys[$b];

			if($direction === SORT_DESC) {
				$compare = -$compare;
			}

			return ($compare !== 0) ? $compare : ($rank[$a] <=> $rank[$b]);

		});

		return $ids;

	}

	// `validateSort()` laisse passer le suffixe `+`, qui vaut l'ordre croissant.
	private static function splitSort(string $sort): array {

		if(str_ends_with($sort, '-')) {
			return [substr($sort, 0, -1), SORT_DESC];
		} else if(str_ends_with($sort, '+')) {
			return [substr($sort, 0, -1), SORT_ASC];
		} else {
			return [$sort, SORT_ASC];
		}

	}

	/**
	 * Le détail de l'essai pour l'export : une ligne par variété, critère et participant, dans l'ordre
	 * de l'essai, réponse ou non : une case vide s'y lit comme vide, et non comme une ligne absente.
	 *
	 * @return list<array{eVariety: Variety, eCriterion: Criterion, eParticipant: Participant, eValue: Value, cPhoto: \Collection, notGrown: bool}>
	 */
	public static function getExport(Trial $eTrial): array {

		$cVariety = VarietyLib::getByTrial($eTrial);
		$cCriterion = CriterionLib::getByTrial($eTrial);
		$cParticipant = ParticipantLib::getParticipating($eTrial);

		[$answers, $notGrown] = self::getAnswers($cParticipant);

		$rows = [];

		foreach($cVariety as $varietyId => $eVariety) {

			foreach($cCriterion as $criterionId => $eCriterion) {

				foreach($cParticipant as $participantId => $eParticipant) {

					$answer = $answers[$criterionId][$varietyId][$participantId] ?? [
						'eValue' => new Value(),
						'cPhoto' => new \Collection(),
					];

					$rows[] = [
						'eVariety' => $eVariety,
						'eCriterion' => $eCriterion,
						'eParticipant' => $eParticipant,
						'eValue' => $answer['eValue'],
						'cPhoto' => $answer['cPhoto'],
						'answer' => self::getAnswer($eCriterion, $answer['eValue'], $answer['cPhoto']),
						'notGrown' => isset($notGrown[$varietyId][$participantId]),
					];

				}

			}

		}

		return $rows;

	}

	/**
	 * Le détail d'une case pour le panneau : chaque participant avec sa réponse, sa remarque et ses
	 * photos, ceux qui ont répondu d'abord, dans l'ordre de leur numéro.
	 *
	 * @return array{0: array, 1: array}
	 */
	public static function getCase(Trial $eTrial, Variety $eVariety, Criterion $eCriterion): array {

		$cParticipant = ParticipantLib::getParticipating($eTrial);

		// Chaque lecture commence par le participant, que portent en tête les index de ces trois tables.
		$participants = $cParticipant->getIds();

		$cValue = $cParticipant->empty() ? new \Collection() : Value::model()
			->select(Value::getSelection())
			->whereParticipant('IN', $participants)
			->whereVariety($eVariety)
			->whereCriterion($eCriterion)
			->getCollection(index: 'participant');

		$cPhoto = $cParticipant->empty() ? new \Collection() : Photo::model()
			->select(['id', 'participant', 'hash', 'caption', 'takenAt'])
			->whereParticipant('IN', $participants)
			->whereVariety($eVariety)
			->whereCriterion($eCriterion)
			->sort(['takenAt' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

		$notGrown = $cParticipant->empty() ? [] : ParticipantVariety::model()
			->whereParticipant('IN', $participants)
			->whereVariety($eVariety)
			->whereNotGrown(TRUE)
			->getColumn('participant')
			->getIds();

		$answers = [];
		$rows = [];

		foreach($cParticipant as $participantId => $eParticipant) {

			$answers[$participantId] = [
				'eValue' => $cValue->offsetExists($participantId) ? $cValue[$participantId] : new Value(),
				'cPhoto' => $cPhoto->find(fn(Photo $ePhoto) => $ePhoto['participant']['id'] === $participantId),
			];

			$rows[$participantId] = [
				'eParticipant' => $eParticipant,
				'answer' => self::getAnswer($eCriterion, $answers[$participantId]['eValue'], $answers[$participantId]['cPhoto']),
				'notGrown' => in_array($participantId, $notGrown, TRUE),
			] + $answers[$participantId];

		}

		$answered = array_filter($rows, fn(array $row) => $row['answer'] !== NULL);
		$silent = array_filter($rows, fn(array $row) => $row['answer'] === NULL);

		$result = self::getResult($eCriterion, array_intersect_key($answers, $answered), count($notGrown));

		return [$result, array_values($answered + $silent)];

	}

}
?>
