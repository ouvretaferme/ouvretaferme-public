<?php
namespace trial;

/**
 * La synthèse d'un essai pour l'équipe : le tableau des critères par variété, une section par critère, ou une
 * section par participant, sous une même rangée qui dit où en sont les saisies. Les noms des participants y
 * paraissent toujours : l'anonymat vaut entre participants, pour le public et pour l'export.
 *
 * La page publique de l'essai (`$public`) réunit la Présentation, le tableau et les sections par critère, sans tri
 * ni détail d'une case : le public ne lit que la Présentation, puis les notes et les chiffres (décidé le 2026-12-16),
 * à partir de `TrialSetting::FLOOR` fermes par case (`SynthesisLib::getForPublic()`).
 */
class SynthesisUi {

	// Qui lit le tableau de comparaison (`getComparison()`), du plus ouvert au plus fermé
	const READER_TEAM = 'team';
	const READER_PUBLIC = 'public';
	const READER_PARTICIPANT = 'participant';

	public function __construct(
		protected bool $public = FALSE
	) {

		\Asset::css('trial', 'trial.css');
		\Asset::js('trial', 'trial.js');

	}

	public static function getAnchor(Criterion $eCriterion): string {
		return 'trial-criterion-'.$eCriterion['id'];
	}

	public static function urlDetail(Trial $eTrial, Variety $eVariety, Criterion $eCriterion): string {
		return '/trial/trial:detail?id='.$eTrial['id'].'&variety='.$eVariety['id'].'&criterion='.$eCriterion['id'];
	}

	/**
	 * La rangée des trois vues de l'onglet : où en sont les saisies à gauche, la bascule à droite.
	 */
	protected function getViews(Trial $eTrial, string $view): string {

		return \main\DesignUi::getActionBar($this->getProgress($eTrial), $this->getViewTabs($eTrial, $view, [
			'synthesis' => s("Comparaison"),
			'byCriterion' => s("Par critère"),
			'byParticipant' => s("Remarques et photos"),
		]));

	}

	// Un participant n'apprend pas où en sont les saisies des autres.
	protected function getViewsForParticipant(Trial $eTrial, string $view): string {

		return \main\DesignUi::getActionBar('<div></div>', $this->getViewTabs($eTrial, $view, [
			'results' => s("Comparaison"),
			'resultsByCriterion' => s("Par critère"),
		]));

	}

	protected function getViewTabs(Trial $eTrial, string $selected, array $views): string {

		$h = '<span class="tabs-item tabs-sm">';
			foreach($views as $view => $label) {
				$h .= '<a href="'.TrialUi::url($eTrial, $view).'" class="tab-item'.($view === $selected ? ' selected' : '').'">'.$label.'</a>';
			}
		$h .= '</span>';

		return $h;

	}

	protected function getProgress(Trial $eTrial): string {

		if($eTrial['participants'] === 0) {
			return '<span class="util-annotation">'.s("Aucun participant").'</span>';
		}

		$url = TrialUi::url($eTrial, 'participants');

		$items = [
			\main\DesignUi::getFiguresLineItem(s("{finished} sur {total}", ['finished' => $eTrial['participantsFinished'], 'total' => $eTrial['participants']]), p("saisie terminée", "saisies terminées", $eTrial['participants']), $url),
		];

		if($eTrial['participantsStarted'] > 0) {
			$items[] = \main\DesignUi::getFiguresLineItem((string)$eTrial['participantsStarted'], $eTrial->isClosed() ? p("non terminée", "non terminées", $eTrial['participantsStarted']) : s("en cours"), $url);
		}

		if($eTrial['participantsWaiting'] > 0) {
			$items[] = \main\DesignUi::getFiguresLineItem((string)$eTrial['participantsWaiting'], p("non commencée", "non commencées", $eTrial['participantsWaiting']), $url);
		}

		return \main\DesignUi::getFiguresLine($items);

	}

	/**
	 * Par critère : le menu en ancres, puis chaque critère dans sa section.
	 */
	public function getByCriterion(Trial $eTrial, \Collection $cVariety, \Collection $cCriterion, \Collection $cParticipant): string {

		$options = '';
		$content = '';

		foreach($cCriterion as $eCriterion) {
			$options .= $this->getCriterionOption($eCriterion, $options === '');
			$content .= $this->getSection($eTrial, $eCriterion, $cVariety, $cParticipant);
		}

		return $this->getStack($this->getViews($eTrial, 'byCriterion').$this->getAside($options, $content, ['class' => 'hide-md-down']));

	}

	/**
	 * La page publique : la Présentation, le tableau, puis chaque critère dans sa section. `$cVarietySorted` porte les
	 * colonnes du tableau (`SynthesisLib::sortVarieties()`). Sans aucune case au seuil, une phrase remplace les résultats.
	 */
	public function getPublic(Trial $eTrial, \Collection $cVariety, \Collection $cVarietySorted, \Collection $cCriterion, \Collection $cParticipant, \Collection $cFunder): string {

		$options = \main\DesignUi::getFilterOption('<span>'.s("Présentation").'</span>', ['href' => '#trial-criterion-presentation'], selected: TRUE);
		$content = $this->getPresentation($eTrial, $cParticipant, $cFunder);

		if($this->hasValue($cCriterion)) {

			$options .= \main\DesignUi::getFilterOption('<span>'.s("Comparaison").'</span>', ['href' => '#trial-criterion-synthesis']);

			$content .= '<section id="trial-criterion-synthesis" class="trial-results-section util-stack">';
				$content .= \main\DesignUi::getTitle('h3', s("Comparaison"));
				$content .= $this->getComparison($eTrial, $cVarietySorted, $cCriterion, $cCriterion->getIds(), reader: self::READER_PUBLIC);
			$content .= '</section>';

			foreach($cCriterion as $eCriterion) {
				$options .= $this->getCriterionOption($eCriterion);
				$content .= $this->getSection($eTrial, $eCriterion, $cVariety, $cParticipant);
			}

		} else {
			$content .= $this->getBelowFloorEverywhere();
		}

		return $this->getStack($this->getAside($options, $content, ['class' => 'hide-md-down']));

	}

	protected function getCriterionOption(Criterion $eCriterion, bool $selected = FALSE): string {
		return \main\DesignUi::getFilterOption('<span>'.CriterionUi::getName($eCriterion).'</span>', ['href' => '#'.self::getAnchor($eCriterion)], $selected);
	}

	// La bascule de vue et le corps de l'onglet : l'écart entre les deux appartient à leur conteneur, non à la bascule.
	protected function getStack(string $content): string {
		return '<div class="util-stack">'.$content.'</div>';
	}

	/**
	 * La Présentation de la page publique : la description, l'espèce, la saison et le nombre de participants, la date
	 * limite d'un essai rouvert, puis les financeurs. Dans le groupe, les réglages de l'essai portent la même chose
	 * (`TrialUi::getSettings()`).
	 */
	protected function getPresentation(Trial $eTrial, \Collection $cParticipant, \Collection $cFunder): string {

		$h = '<section id="trial-criterion-presentation" class="trial-results-section util-stack">';

			$h .= \main\DesignUi::getTitle('h3', s("Présentation"));

			if($eTrial['presentation'] !== NULL) {
				$h .= '<div class="util-block">'.new \editor\EditorUi()->value($eTrial['presentation']).'</div>';
			}

			$figures = [
				\main\DesignUi::getFigure(\main\DesignUi::getVignette('span', \plant\PlantUi::getVignette($eTrial['plant'], '1.75rem'), '<span>'.encode($eTrial['plant']['name']).'</span>'), s("Espèce")),
				\main\DesignUi::getFigure((string)$eTrial['season'], s("Saison")),
				\main\DesignUi::getFigure((string)$cParticipant->count(), p("participant", "participants", $cParticipant->count())),
			];

			if($eTrial->isOpen() and $eTrial['deadline'] !== NULL) {
				$figures[] = \main\DesignUi::getFigure(\util\DateUi::numeric($eTrial['deadline'], \util\DateUi::DATE), s("Date limite de saisie"));
			}

			$h .= \main\DesignUi::getFigures($figures);

			if($cFunder->notEmpty()) {
				$h .= \main\DesignUi::getTitle('h4', s("Financeurs"));
				$h .= new FunderUi()->getCards($cFunder);
			}

		$h .= '</section>';

		return $h;

	}

	/**
	 * Remarques et photos : le menu des participants en ancres, chacun avec son nombre d'observations, puis
	 * une section par participant, ses observations rangées par variété. Ceux qui n'ont rien écrit ni
	 * photographié tiennent dans une dernière section.
	 */
	public function getByParticipant(Trial $eTrial, \Collection $cVariety, \Collection $cCriterion, \Collection $cParticipant): string {

		$h = $this->getViews($eTrial, 'byParticipant');

		if($cParticipant->empty()) {
			return $this->getStack($h.\main\DesignUi::getBlockEmpty(s("Aucun participant")));
		}

		$cParticipantWith = $cParticipant->find(fn(Participant $eParticipant) => $eParticipant['observationsCount'] > 0);
		$cParticipantWithout = $cParticipant->find(fn(Participant $eParticipant) => $eParticipant['observationsCount'] === 0);

		$options = '';
		$selected = TRUE;

		foreach($cParticipantWith as $eParticipant) {
			$options .= \main\DesignUi::getFilterOption('<span>'.$eParticipant->getName(forTeam: TRUE).'</span>', ['href' => '#'.self::getParticipantAnchor($eParticipant)], $selected, (string)$eParticipant['observationsCount']);
			$selected = FALSE;
		}

		if($cParticipantWithout->notEmpty()) {
			$options .= \main\DesignUi::getFilterOption('<span>'.s("Sans remarque ni photo").'</span>', ['href' => '#trial-participant-none'], $selected);
		}

		$content = '';

		foreach($cParticipantWith as $eParticipant) {

			$content .= '<section id="'.self::getParticipantAnchor($eParticipant).'" class="trial-results-section util-stack">';

				$content .= \main\DesignUi::getTitle('h3', $eParticipant->getName(forTeam: TRUE));

				if($eParticipant->isAnonymous()) {
					$content .= '<div class="util-annotation">'.s("Anonyme dans le fichier exporté").'</div>';
				}

				$varieties = '';

				foreach($eParticipant['observations'] as $varietyId => $observations) {

					$rows = '';

					foreach($observations as $criterionId => $cell) {
						$rows .= $this->getObservation($cCriterion[$criterionId], $cell);
					}

					$varieties .= '<div>'.\main\DesignUi::getTitle('h5', encode($cVariety[$varietyId]['name'])).\main\DesignUi::getRows($rows, 'truncate').'</div>';

				}

				$content .= '<div class="util-stack">'.$varieties.'</div>';

			$content .= '</section>';

		}

		if($cParticipantWithout->notEmpty()) {

			$content .= '<section id="trial-participant-none" class="trial-results-section util-stack">';
				$content .= \main\DesignUi::getTitle('h3', s("Sans remarque ni photo"));
				$content .= '<p class="util-annotation">'.implode(', ', $cParticipantWithout->makeArray(fn(Participant $eParticipant) => $eParticipant->isAnonymous() ?
					s("{value} (anonyme dans le fichier exporté)", $eParticipant->getName(forTeam: TRUE)) :
					$eParticipant->getName(forTeam: TRUE)
				)).'</p>';
			$content .= '</section>';

		}

		return $this->getStack($h.$this->getAside($options, $content, ['class' => 'hide-sm-down']));

	}

	// La colonne des ancres à gauche, que `TrialSynthesis.start()` suit au défilement, et les sections à sa droite.
	protected function getAside(string $options, string $content, array $sideAttributes = []): string {

		return \main\DesignUi::getLayoutAsideStart(
			\main\DesignUi::getFilterNav($options, 'wrap'),
			'<div class="util-stack">'.$content.'</div>',
			'16rem',
			'nav',
			$sideAttributes,
			['onrender' => 'TrialSynthesis.start(this)']
		);

	}

	protected static function getParticipantAnchor(Participant $eParticipant): string {
		return 'trial-participant-'.$eParticipant['id'];
	}

	/**
	 * Un rang : le critère et la réponse, puis ce que le participant a écrit ou photographié, sous les
	 * deux et sur toute la largeur. La réponse à un critère texte est elle-même ce qu'il a écrit.
	 */
	protected function getObservation(Criterion $eCriterion, array $cell): string {

		$answer = $cell['answer'];
		$eValue = $cell['eValue'];

		$h = '<span>'.CriterionUi::getName($eCriterion).'</span>';

		if($answer !== NULL and in_array($eCriterion['type'], [Criterion::TEXT, Criterion::PHOTO], TRUE) === FALSE) {
			$h .= '<div>'.$this->getAnswerValue($eCriterion, $answer);
			// L'échelle d'un symptôme se lit sous sa réponse : « 3 sur 5 » ne dit pas quel sens a le 5.
			if($eCriterion['type'] === Criterion::SYMPTOM) {
				$h .= '<div class="util-annotation">'.self::getTypeLabel($eCriterion).'</div>';
			}
			$h .= '</div>';
		}

		if($eCriterion['type'] === Criterion::TEXT and $answer !== NULL) {
			$h .= '<div class="util-annotation">'.\util\TextUi::multiline($answer).'</div>';
		}

		if($eValue->notEmpty() and $eValue['note'] !== NULL) {
			$h .= '<div class="util-annotation">'.\util\TextUi::multiline($eValue['note']).'</div>';
		}

		if($cell['cPhoto']->notEmpty()) {
			$h .= '<div class="util-annotation">'.$this->getPhotos($cell['cPhoto']).'</div>';
		}

		if($eValue->notEmpty() and $eValue->isCorrected()) {
			$h .= '<div class="util-annotation">'.s("Corrigée par l'équipe de l'essai").'</div>';
		}

		return \main\DesignUi::getRow('div', $h);

	}

	protected function getPhotos(\Collection $cPhoto): string {

		$ui = new PhotoFileUi();

		$h = '<div class="trial-results-photos">';
			foreach($cPhoto as $ePhoto) {
				$h .= '<a href="'.$ui->getUrlByHash($ePhoto['hash'], 'l').'" target="_blank"><img class="trial-results-photo-image" src="'.$ui->getUrlByHash($ePhoto['hash'], 'm').'" loading="lazy"/></a>';
			}
		$h .= '</div>';

		return $h;

	}

	public static function getTypeLabel(Criterion $eCriterion): string {

		return match($eCriterion['type']) {
			Criterion::RATING => s("Note de 1 à 5"),
			Criterion::SYMPTOM => s("De 1, aucun symptôme, à 5, attaque très forte"),
			Criterion::NUMBER => ($eCriterion['unit'] === NULL) ? s("Nombre") : s("Nombre, en {value}", encode($eCriterion['unit'])),
			Criterion::YIELD => match($eCriterion['yieldBasis']) {
				Criterion::SQUARE_METER => s("Rendement, en kg/m²"),
				Criterion::PLANT => $eCriterion['trial']->isFruit() ? s("Rendement, en kg/arbre") : s("Rendement, en kg/plant"),
			},
			Criterion::DATE => s("Date"),
			Criterion::CHOICE_SINGLE => s("Liste, un seul choix"),
			Criterion::CHOICE_MULTIPLE => s("Liste, plusieurs choix possibles"),
			Criterion::BOOLEAN => s("Oui ou non"),
			Criterion::TEXT => s("Texte"),
			Criterion::PHOTO => s("Photos"),
		};

	}

	/**
	 * Une section, rendue seule quand elle se trie : son tri passe par l'action `section`, en GET, et
	 * l'adresse de la page le garde pour ce critère.
	 */
	public function getSection(Trial $eTrial, Criterion $eCriterion, \Collection $cVariety, \Collection $cParticipant): string {

		$h = '<section id="'.self::getAnchor($eCriterion).'" class="trial-results-section util-stack">';

			$h .= $this->getSectionTitle($eCriterion);

			// L'axe est vide sans réponse à y poser, et la légende n'a alors rien à nommer
			if($eCriterion['axis'] !== []) {
				$h .= \main\DesignUi::getLegend([
					\main\DesignUi::getLegendItem(s("une réponse"), \main\DesignUi::getRailDot()),
					\main\DesignUi::getLegendItem(s("deux réponses égales"), \main\DesignUi::getRailDot(count: 2)),
					\main\DesignUi::getLegendItem(s("la moyenne"), \main\DesignUi::getLegendMark('util-legend-mark-marker')),
				]);
			}

			$h .= $this->getResults($eTrial, $eCriterion, $cVariety, $cParticipant);

		$h .= '</section>';

		return $h;

	}

	protected function getSectionTitle(Criterion $eCriterion): string {

		$h = \main\DesignUi::getTitle('h3', CriterionUi::getName($eCriterion));

		$type = self::getTypeLabel($eCriterion);

		// Le type ne se répète pas sous un critère qui porte déjà son nom (« Photos » sous « Photos »).
		if(mb_strtolower(strip_tags($type)) !== mb_strtolower(html_entity_decode(CriterionUi::getName($eCriterion)))) {
			$h .= '<p class="util-annotation">'.$type.'</p>';
		}

		return $h;

	}

	protected function getResults(Trial $eTrial, Criterion $eCriterion, \Collection $cVariety, \Collection $cParticipant): string {

		$search = $eCriterion['search'];

		$url = \util\HttpUi::setArgument(TrialUi::url($eTrial, 'byCriterion'), 'criterion', $eCriterion['id']);
		$ajax = '/trial/trial:section?id='.$eTrial['id'].'&criterion='.$eCriterion['id'];

		// Le public lit les sections dans l'ordre que l'équipe leur a donné, sans les trier.
		$sort = $this->public ?
			fn(string $property, string $label, int $direction = SORT_ASC) => $label :
			fn(string $property, string $label, int $direction = SORT_ASC) => $search->linkSort($property, $label, $direction, url: $url, ajax: $ajax);

		$total = $cParticipant->count();

		$valueHead = self::getValueHead($eCriterion);

		[$chartHead, $valueDirection] = match($eCriterion['type']) {
			Criterion::RATING => [s("Répartition des notes"), SORT_DESC],
			Criterion::SYMPTOM => [s("Répartition des notes"), SORT_ASC],
			Criterion::NUMBER, Criterion::YIELD => [s("Les réponses"), SORT_DESC],
			Criterion::DATE => [s("Première et dernière réponse"), SORT_ASC],
			Criterion::BOOLEAN => [s("Part de oui"), SORT_DESC],
			Criterion::CHOICE_SINGLE, Criterion::CHOICE_MULTIPLE => [s("Participants par choix"), SORT_DESC],
			Criterion::TEXT, Criterion::PHOTO => ['', SORT_ASC],
		};

		if($eCriterion['type'] === Criterion::TEXT) {

			$h = '<div class="util-table util-table-stack util-table-stack-compact util-table-stack-headed util-list-cards trial-results-text">';
				$h .= '<div class="util-table-head"><div class="util-table-stack-headed-subject">'.$sort('variety', s("Variété")).'</div><div class="util-table-stack-table-only">'.$valueHead.'</div></div>';

				foreach($eCriterion['sorted'] as $varietyId) {

					$result = $eCriterion['results'][$varietyId];

					$content = '';

					foreach(($result['answered'] > 0) ? $result['texts'] : [] as $participantId => $text) {
						$content .= '<div>'.\util\TextUi::multiline($text).'<br/><span class="util-annotation">'.$cParticipant[$participantId]->getName(forTeam: TRUE).'</span></div>';
					}

					$h .= '<div class="util-table-row"><div><b>'.encode($cVariety[$varietyId]['name']).'</b></div><div class="util-table-stack-block">'.($content === '' ? $this->getNone() : '<div class="util-stack">'.$content.'</div>').'</div></div>';

				}

			$h .= '</div>';

			return $h;

		}

		if($eCriterion['type'] === Criterion::PHOTO) {

			$ui = new PhotoFileUi();

			$h = '<div class="util-table util-table-stack util-table-stack-compact util-table-stack-headed util-list-cards trial-results-list">';
				$h .= '<div class="util-table-head"><div class="util-table-stack-headed-subject">'.$sort('variety', s("Variété")).'</div><div class="util-table-stack-table-only">'.$valueHead.'</div><div>'.$sort('answered', s("Répondants"), SORT_DESC).'</div></div>';

				foreach($eCriterion['sorted'] as $varietyId) {

					$result = $eCriterion['results'][$varietyId];

					$content = $this->getNone();

					if($result['answered'] > 0) {

						$content = '<div class="trial-results-photos">';

							foreach($result['photos'] as $cPhoto) {
								foreach($cPhoto as $ePhoto) {
									$content .= '<a href="'.$ui->getUrlByHash($ePhoto['hash'], 'l').'" target="_blank"><img class="trial-results-photo-image" src="'.$ui->getUrlByHash($ePhoto['hash'], 'm').'" loading="lazy"/></a>';
								}
							}

						$content .= '</div>';

					}

					// L'effectif d'une galerie compte les participants, pas les photos.
					$h .= '<div class="util-table-row"><div><b>'.encode($cVariety[$varietyId]['name']).'</b></div><div class="util-table-stack-block">'.$content.'</div><div class="util-table-stack-action util-table-stack-muted">'.$this->getHeadcount($result, $total).'</div></div>';

				}

			$h .= '</div>';

			return $h;

		}

		// Un choix peut être aussi long que le nom de la variété : au téléphone, il se lit dessous et son graphique après lui,
		// là où les autres valeurs font face au nom.
		$isChoice = in_array($eCriterion['type'], [Criterion::CHOICE_SINGLE, Criterion::CHOICE_MULTIPLE], TRUE);

		$answeredSort = $sort('answered', s("Répondants"), SORT_DESC);

		$h = '<div class="util-table'.($this->public ? '' : ' util-table-hover').' util-table-stack util-table-stack-compact util-table-stack-headed util-table-middle util-list-cards trial-results-chart">';
			$h .= '<div class="util-table-head trial-results-head">';
				// Au téléphone, chaque nom se pose au-dessus de ce qu'il nomme, sur la première ou la seconde rangée.
				$h .= '<div class="util-table-stack-headed-subject">'.$sort('variety', s("Variété")).($isChoice ? \main\DesignUi::getHeadBelow($sort('value', $valueHead, $valueDirection)) : '').'</div>';
				$h .= '<div'.($isChoice ? ' class="util-table-stack-table-only"' : '').'>'.$sort('value', $valueHead, $valueDirection).($isChoice ? '' : \main\DesignUi::getHeadBelow($answeredSort)).'</div>';
				// Au téléphone, la moyenne seule porte le tri par la valeur : le graphique trie de même, et l'en-tête ne nomme
				// pas deux fois le même ordre.
				$h .= '<div class="util-table-stack-table-only trial-results-graph">'.$sort('value', $chartHead, $valueDirection).'</div>';
				$h .= '<div class="util-table-edge-end'.($isChoice ? '' : ' util-table-stack-table-only').'">'.$answeredSort.'</div>';
				$h .= $this->public ? '' : '<div class="util-table-stack-card-only"></div>';
			$h .= '</div>';

			foreach($eCriterion['sorted'] as $varietyId) {

				$eVariety = $cVariety[$varietyId];
				$result = $eCriterion['results'][$varietyId];

				if($result['value'] === NULL) {
					// Des réponses sans valeur, sur la page publique seule, sont une case sous le seuil
					[$value, $chart] = [($result['answered'] > 0) ? $this->getBelowFloor() : $this->getNone(), ''];
				} else {
					[$value, $chart] = $this->getCell($eCriterion, $varietyId, $result);
				}

				// Le détail d'une case nomme les participants : il reste à l'équipe.
				$tag = $this->public ? 'div' : 'a';

				$h .= '<'.$tag.($this->public ? '' : ' href="'.self::urlDetail($eTrial, $eVariety, $eCriterion).'"').' class="util-table-row">';
					$h .= '<div><b>'.encode($eVariety['name']).'</b></div>';
					$h .= '<div'.($isChoice ? '' : ' class="util-table-stack-action util-table-stack-action-text"').'>'.$value.'</div>';
					$h .= '<div class="trial-results-graph'.($isChoice ? ' util-table-stack-block' : '').'">'.$chart.'</div>';
					$h .= '<div class="util-list-state util-table-edge-end util-table-stack-muted trial-results-answered">'.$this->getHeadcount($result, $total).'</div>';
					$h .= $this->public ? '' : '<div class="util-table-stack-action util-table-stack-card-only">'.\Asset::icon('chevron-right').'</div>';
				$h .= '</'.$tag.'>';

			}

		$h .= '</div>';

		return $h;

	}

	protected static function getValueHead(Criterion $eCriterion): string {

		return match($eCriterion['type']) {
			Criterion::RATING, Criterion::SYMPTOM, Criterion::NUMBER, Criterion::YIELD => s("Moyenne"),
			Criterion::DATE => s("Date médiane"),
			Criterion::BOOLEAN => s("Oui"),
			Criterion::CHOICE_SINGLE, Criterion::CHOICE_MULTIPLE => s("Le plus cité"),
			Criterion::TEXT => s("Ce qu'en disent les participants"),
			Criterion::PHOTO => s("Les photos"),
		};

	}

	/**
	 * Les résultats d'un essai clôturé, pour un participant : le tableau de comparaison. Un essai publié (`$eCommunity`)
	 * y dit les nombres de sa page publique (`SynthesisLib::getForPublic()`), un essai privé aucun effectif
	 * (`SynthesisLib::getForParticipant()`).
	 */
	public function getTableForParticipant(Trial $eTrial, \Collection $cVariety, \Collection $cCriterion, \structure\Community $eCommunity): string {

		$published = $eCommunity->notEmpty();

		if(($published ? $this->hasValue($cCriterion) : $this->hasSharedValue($cCriterion)) === FALSE) {
			return $this->getBelowFloorEverywhere();
		}

		return $this->getStack(
			$this->getViewsForParticipant($eTrial, 'results').
			$this->getComparison($eTrial, $cVariety, $cCriterion, $cCriterion->getIds(), reader: $published ? self::READER_PUBLIC : self::READER_PARTICIPANT, urlCriterion: TrialUi::url($eTrial, 'resultsByCriterion'))
		);

	}

	/**
	 * Les mêmes résultats par critère et par variété, la réponse du participant à côté de la moyenne des fermes
	 * (`SynthesisLib::getForParticipant()`). Ni tri, ni graphique, dont chacun montrerait des réponses une à une.
	 */
	public function getForParticipant(Trial $eTrial, \Collection $cVariety, \Collection $cCriterion): string {

		if($this->hasSharedValue($cCriterion) === FALSE) {
			return $this->getBelowFloorEverywhere();
		}

		$options = '';
		$content = '';

		foreach($cCriterion as $eCriterion) {
			$options .= \main\DesignUi::getFilterOption('<span>'.CriterionUi::getName($eCriterion).'</span>', ['href' => '#'.self::getAnchor($eCriterion)], $options === '');
			$content .= $this->getSectionForParticipant($eCriterion, $cVariety);
		}

		return $this->getStack($this->getViewsForParticipant($eTrial, 'resultsByCriterion').$this->getAside($options, $content, ['class' => 'hide-md-down']));

	}

	/** Une case au moins atteint le seuil, sur un critère quelconque. */
	protected function hasSharedValue(\Collection $cCriterion): bool {

		foreach($cCriterion as $eCriterion) {
			foreach($eCriterion['results'] as ['value' => $value, 'choices' => $choices]) {

				if($value !== NULL or $choices !== []) {
					return TRUE;
				}

			}
		}

		return FALSE;

	}

	/** Une case au moins porte une valeur, sur un critère quelconque. */
	protected function hasValue(\Collection $cCriterion): bool {

		foreach($cCriterion as $eCriterion) {
			foreach($eCriterion['results'] as ['value' => $value]) {

				if($value !== NULL) {
					return TRUE;
				}

			}
		}

		return FALSE;

	}

	protected function getBelowFloor(): string {
		return '<span class="color-muted">'.s("Moins de {value} fermes", TrialSetting::FLOOR).'</span>';
	}

	protected function getBelowFloorEverywhere(): string {
		return \main\DesignUi::getBlockEmpty('', s("Moins de {value} fermes ont répondu pour chacune des variétés.", TrialSetting::FLOOR));
	}

	protected function getSectionForParticipant(Criterion $eCriterion, \Collection $cVariety): string {

		$answerHead = s("Votre réponse");
		$valueHead = self::getValueHead($eCriterion);

		$h = '<section id="'.self::getAnchor($eCriterion).'" class="trial-results-section util-stack">';

			$h .= $this->getSectionTitle($eCriterion);

			$h .= '<table class="util-table-stack util-list-cards util-table-stack-equal util-table-stack-equal-head trial-results-mine">';

				$h .= '<thead>';
					// Au téléphone, les noms des deux valeurs, une fois au-dessus des cartes
					$h .= '<tr class="util-table-stack-head util-table-stack-card-only"><th>'.$answerHead.'</th><th>'.$valueHead.'</th></tr>';
					$h .= '<tr><th>'.s("Variété").'</th><th>'.$answerHead.'</th><th>'.$valueHead.'</th></tr>';
				$h .= '</thead>';

				$h .= '<tbody>';

					foreach($eCriterion['sorted'] as $varietyId) {

						$result = $eCriterion['results'][$varietyId];

						$h .= '<tr>';
							$h .= '<td class="util-list-subject">'.encode($cVariety[$varietyId]['name']).'</td>';
							$h .= '<td data-label="'.$answerHead.'">'.$this->getOwnAnswer($eCriterion, $result).'</td>';
							$h .= '<td data-label="'.$valueHead.'">'.$this->getSharedValue($eCriterion, $result).'</td>';
						$h .= '</tr>';

					}

				$h .= '</tbody>';

			$h .= '</table>';

		$h .= '</section>';

		return $h;

	}

	protected function getOwnAnswer(Criterion $eCriterion, array $result): string {

		if($result['notGrown']) {
			return ValueUi::getNotGrown();
		}

		if($result['answer'] === NULL) {
			return $this->getNone();
		}

		return match($eCriterion['type']) {
			Criterion::RATING => \main\DesignUi::getRating((float)$result['answer']),
			// La date se lit à côté de la date médiane, sans l'année
			Criterion::DATE => \util\DateUi::textual($result['answer'], \util\DateUi::DAY_MONTH),
			// La graisse va à la moyenne des fermes, dans la colonne voisine
			Criterion::SYMPTOM, Criterion::NUMBER, Criterion::YIELD => strip_tags($this->getAnswerValue($eCriterion, $result['answer'])),
			default => $this->getAnswerValue($eCriterion, $result['answer']),
		};

	}

	protected function getSharedValue(Criterion $eCriterion, array $result): string {

		if($result['choices'] !== []) {
			return '<b>'.encode(implode(', ', array_map(fn(int $id) => $eCriterion['cCriterionChoice'][$id]['name'], $result['choices']))).'</b>';
		}

		if($result['value'] === NULL) {
			return $this->getBelowFloor();
		}

		// La colonne se nomme « Oui », le mot ne se répète pas dans ses cases
		if($eCriterion['type'] === Criterion::BOOLEAN) {
			return '<b>'.s("{value} %", round($result['value'] * 100)).'</b>';
		}

		return $this->getValue($eCriterion, $result);

	}

	/**
	 * La valeur et sa représentation sur une ligne de section.
	 *
	 * @return array{0: string, 1: string}
	 */
	protected function getCell(Criterion $eCriterion, int $varietyId, array $result): array {

		return [
			$this->getValue($eCriterion, $result),
			match($eCriterion['type']) {
				Criterion::RATING => $this->getDistribution($result),
				Criterion::SYMPTOM => $this->getDistribution($result, 'trial-bars-severity'),
				Criterion::NUMBER, Criterion::YIELD => $this->getRail($eCriterion, $varietyId),
				Criterion::DATE => $this->getSpan($result),
				Criterion::BOOLEAN => \main\DesignUi::getProgress([[$result['value'] * 100, 'chart']]),
				Criterion::CHOICE_SINGLE, Criterion::CHOICE_MULTIPLE => $this->getChoices($eCriterion, $result),
			}
		];

	}

	// Le chiffre d'une case, seul : le détail le reprend sans le graphique de la ligne.
	protected function getValue(Criterion $eCriterion, array $result): string {

		return match($eCriterion['type']) {
			Criterion::RATING => \main\DesignUi::getRating($result['value'], withValue: TRUE),
			Criterion::SYMPTOM => s("{value} sur 5", '<b>'.\util\TextUi::number($result['value'], 1).'</b>'),
			Criterion::NUMBER, Criterion::YIELD => self::getMean($eCriterion, $result['value']),
			Criterion::DATE => '<b>'.\util\DateUi::textual($result['value'], \util\DateUi::DAY_MONTH).'</b>',
			Criterion::BOOLEAN => '<b>'.s("{value} % de oui", round($result['value'] * 100)).'</b>',
			// Des choix cités autant l'un que l'autre se lisent tous.
			Criterion::CHOICE_SINGLE, Criterion::CHOICE_MULTIPLE => '<b>'.encode(implode(', ', array_map(fn(int $id) => $eCriterion['cCriterionChoice'][$id]['name'], array_keys($result['choices'], $result['value'], TRUE)))).'</b>',
		};

	}

	public static function getMean(Criterion $eCriterion, float $value): string {

		if($eCriterion['type'] === Criterion::YIELD) {
			return '<b>'.ValueUi::getYield($eCriterion, $value).'</b>';
		}

		$number = '<b>'.\util\TextUi::number($value, (abs($value) >= 100) ? 0 : 1).'</b>';

		return ($eCriterion['unit'] === NULL) ? $number : $number.' '.encode($eCriterion['unit']);

	}

	/**
	 * Combien de participants ont donné chaque note, de 1 à 5 ; la plus fréquente va en haut. Chaque barre
	 * prend le ton de sa note : du vert clair au vert foncé pour une note (`trial-bars-rating`, demandé le
	 * 2026-12-18), du clair à l'orange foncé pour une note de symptômes (`trial-bars-severity`, décidé le
	 * 2026-12-10).
	 */
	protected function getDistribution(array $result, string $class = 'trial-bars-rating'): string {

		$h = '<div class="trial-results-bars">';
			$h .= '<div class="util-bars '.$class.'" style="--bars: 5">';
				foreach($result['distribution'] as $count) {
					$h .= '<span style="--bar: '.round($count / $result['distributionMax'], 2).'"></span>';
				}
			$h .= '</div>';
			$h .= '<div class="util-bars-axis" style="--bars: 5"><span>1</span><span>2</span><span>3</span><span>4</span><span>5</span></div>';
		$h .= '</div>';

		return $h;

	}

	// Chaque réponse est un point sur l'axe du critère, la plage derrière, la moyenne par-dessus.
	protected function getRail(Criterion $eCriterion, int $varietyId): string {

		$axis = $eCriterion['axis'];
		$position = $axis['positions'][$varietyId];

		// Deux points voisins se recouvrent, et le dernier posé passe devant : celui qui porte un nombre vient donc après ceux
		// d'une seule réponse, qui n'ont rien à lire.
		$answers = $position['dots'];
		usort($answers, fn(array $first, array $second) => $first[1] <=> $second[1]);

		$dots = '';

		foreach($answers as [$at, $count]) {
			$dots .= \main\DesignUi::getRailDot($at, $count);
		}

		// Les positions arrivent en pour cent de l'axe. Des réponses toutes égales n'ont pas de plage : getRail()
		// en dessinerait une d'un pour cent, que le repère couvre déjà.
		$ranges = ($position['to'] > $position['from']) ? [[$position['from'], $position['to'], ['light' => TRUE]]] : [];

		$graduation = \main\DesignUi::getGraduation(array_map(fn(float $mark) => \util\TextUi::number($mark, $axis['decimals']), $axis['marks']));

		return \main\DesignUi::getRail(100, $ranges, $position['marker'], $graduation, 'chart', track: $dots, dotted: TRUE);

	}

	protected function getSpan(array $result): string {

		if($result['first'] === $result['last']) {
			return s("toutes le {value}", \util\DateUi::textual($result['first'], \util\DateUi::DAY_MONTH));
		}

		return s("du {first} au {last}", [
			'first' => \util\DateUi::textual($result['first'], \util\DateUi::DAY_MONTH),
			'last' => \util\DateUi::textual($result['last'], \util\DateUi::DAY_MONTH),
		]);

	}

	// Trois choix au plus dans la cellule ; le détail les liste tous.
	protected function getChoices(Criterion $eCriterion, array $result): string {

		$h = '<div class="util-rating-distribution">';

			foreach(array_slice($result['choices'], 0, 3, TRUE) as $choiceId => $count) {
				$h .= '<span class="util-annotation">'.encode($eCriterion['cCriterionChoice'][$choiceId]['name']).'</span>';
				$h .= \main\DesignUi::getProgress([[$count, 'chart']], $result['answered']);
				$h .= '<span class="util-annotation">'.$count.'</span>';
			}

		$h .= '</div>';

		if(count($result['choices']) > 3) {
			$h = '<div class="util-stack util-stack-xs">'.$h.'<div class="util-annotation">'.p("et {value} autre choix", "et {value} autres choix", count($result['choices']) - 3).'</div></div>';
		}

		return $h;

	}

	public static function getChoiceNames(Criterion $eCriterion, \Collection $cValueChoice): string {
		return implode(', ', $cValueChoice->makeArray(fn(ValueChoice $eValueChoice) => $eCriterion['cCriterionChoice'][$eValueChoice['choice']['id']]['name']));
	}

	// Les répondants d'une case, jamais une moyenne sans eux.
	protected function getHeadcount(array $result, int $total): string {

		$h = '<b class="trial-results-headcount">'.s("{answered} sur {total}", ['answered' => $result['answered'], 'total' => $total]).'</b>';

		if($result['notGrown'] > 0) {
			$h .= '<br/><span class="util-annotation">'.p("{value} non cultivée", "{value} non cultivées", $result['notGrown']).'</span>';
		}

		return $h;

	}

	protected function getNone(): string {
		return \util\TextUi::none();
	}

	/**
	 * Comparaison, la vue qui ouvre l'essai : le tableau, dont l'équipe trie les critères.
	 */
	public function getTable(Trial $eTrial, \Collection $cVariety, \Collection $cCriterion, \Search $search, array $sorted): string {

		$h = $this->getViews($eTrial, 'synthesis');

		if($cCriterion->empty() or $cVariety->empty()) {
			return $this->getStack($h.\main\DesignUi::getBlockEmpty(s("Aucune réponse")));
		}

		return $this->getStack($h.$this->getComparison($eTrial, $cVariety, $cCriterion, $sorted, $search, self::READER_TEAM, TrialUi::url($eTrial, 'byCriterion')));

	}

	/**
	 * Une ligne par critère, une variété par colonne, la mieux notée à gauche. Seule une note se teinte : la couleur
	 * ne compare que ce qui se mesure sur la même échelle, et s'arrête à 0,6 pour que le compte se lise.
	 *
	 * Le public et un participant lisent le même tableau, sans tri ni détail d'une case, qui nomme les participants, et
	 * sans les réponses reçues, qui ne servent qu'à qui suit les saisies. Le participant d'un essai privé n'y lit en plus
	 * aucun effectif : c'est la lecture d'un appel qui ne nomme pas son lecteur (`$reader`).
	 *
	 * `$urlCriterion` mène à la section d'un critère, plus bas sur la page publique, dans sa vue ailleurs.
	 */
	protected function getComparison(Trial $eTrial, \Collection $cVariety, \Collection $cCriterion, array $sorted, \Search $search = new \Search(), string $reader = self::READER_PARTICIPANT, string $urlCriterion = ''): string {

		$forTeam = ($reader === self::READER_TEAM);

		$url = TrialUi::url($eTrial, 'synthesis');

		$sort = $forTeam ?
			fn(string $property, string $label, int $direction = SORT_ASC) => $search->linkSort($property, $label, $direction, url: $url) :
			fn(string $property, string $label, int $direction = SORT_ASC) => $label;

		$h = '<div class="util-overflow">';
			$h .= '<table class="table-unstyled tr-bordered td-sticky-first util-heat-table">';

				$h .= '<thead><tr><th>'.$sort('criterion', s("Critère")).'</th>';
					foreach($cVariety as $varietyId => $eVariety) {
						$h .= '<th>'.$sort('variety-'.$varietyId, encode($eVariety['name']), SORT_DESC).'</th>';
					}
				$h .= '</tr></thead>';

				$h .= '<tbody>';

					foreach($sorted as $criterionId) {

						$eCriterion = $cCriterion[$criterionId];

						$h .= '<tr>';
							$h .= '<td><a href="'.$urlCriterion.'#'.self::getAnchor($eCriterion).'">'.CriterionUi::getName($eCriterion).'</a></td>';
							foreach($cVariety as $varietyId => $eVariety) {
								$h .= $this->getTableCell($eTrial, $eVariety, $eCriterion, $eCriterion['results'][$varietyId], $reader);
							}
						$h .= '</tr>';

					}

					if($forTeam) {

						$h .= '<tr><td>'.s("Réponses reçues").'</td>';
							foreach($cVariety as $eVariety) {
								$h .= '<td>'.$this->getReceived($eVariety).'</td>';
							}
						$h .= '</tr>';

					}

				$h .= '</tbody>';

			$h .= '</table>';
		$h .= '</div>';

		return $h;

	}

	// Une variété peu renseignée se voit au bas de sa colonne.
	protected function getReceived(Variety $eVariety): string {

		if($eVariety['grown'] === FALSE) {
			return '<span class="color-muted">'.s("Non cultivée").'</span>';
		}

		if($eVariety['expected'] === 0) {
			return $this->getNone();
		}

		return '<b>'.s("{value} %", round($eVariety['given'] / $eVariety['expected'] * 100)).'</b> <span class="util-annotation">'.s("({given} / {expected})", ['given' => $eVariety['given'], 'expected' => $eVariety['expected']]).'</span>';

	}

	protected function getTableCell(Trial $eTrial, Variety $eVariety, Criterion $eCriterion, array $result, string $reader): string {

		// Un choix n'a pas de valeur ici, mais la liste des plus cités : `getSharedValue()` la rend, ou dit la case sous le seuil.
		if($reader === self::READER_PARTICIPANT) {
			return '<td'.$this->getHeat($eCriterion, $result).'>'.($result['value'] === NULL ? $this->getSharedValue($eCriterion, $result) : $this->getValue($eCriterion, $result)).'</td>';
		}

		if($result['answered'] === 0) {
			return '<td>'.$this->getNone().'</td>';
		}

		// Des réponses sans valeur, dans la seule lecture publique, sont une case sous le seuil
		if($reader === self::READER_PUBLIC and $result['value'] === NULL) {
			return '<td>'.$this->getBelowFloor().'</td>';
		}

		$link = ($reader === self::READER_TEAM) ?
			fn(string $value) => '<a href="'.self::urlDetail($eTrial, $eVariety, $eCriterion).'">'.$value.'</a>' :
			fn(string $value) => $value;

		// La note globale range les variétés, et une variété trop peu notée passe après les autres : sa ligne nomme ce nombre,
		// que les autres critères reprennent entre parenthèses.
		// Le gris d'une annotation ne se lit plus sur la teinte d'une note, où il prend l'encre du texte.
		$class = 'util-annotation'.($eCriterion['type'] === Criterion::RATING ? ' color-text' : '');
		$count = $eCriterion['overall'] ?
			'<div class="'.$class.'">'.p("{value} réponse", "{value} réponses", $result['answered']).'</div>' :
			' <span class="'.$class.'">'.s("({value})", $result['answered']).'</span>';

		return match($eCriterion['type']) {
			Criterion::RATING => '<td'.$this->getHeat($eCriterion, $result).'>'.$link(\main\DesignUi::getRating($result['value'], withValue: TRUE)).$count.'</td>',
			Criterion::SYMPTOM, Criterion::NUMBER, Criterion::YIELD, Criterion::DATE, Criterion::BOOLEAN, Criterion::CHOICE_SINGLE, Criterion::CHOICE_MULTIPLE => '<td>'.$link($this->getValue($eCriterion, $result)).$count.'</td>',
			Criterion::TEXT => '<td>'.$link(p("{value} remarque", "{value} remarques", $result['answered'])).'</td>',
			Criterion::PHOTO => '<td>'.$link(p("{value} photo", "{value} photos", array_sum(array_map(fn(\Collection $cPhoto) => $cPhoto->count(), $result['photos'])))).'</td>',
		};

	}

	protected function getHeat(Criterion $eCriterion, array $result): string {

		if($eCriterion['type'] !== Criterion::RATING or $result['value'] === NULL) {
			return '';
		}

		return ' class="util-heat" style="--heat: '.round(($result['value'] - 1) / 4 * 0.6, 2).'"';

	}

	/**
	 * Le panneau d'une case : le résumé, puis chaque participant avec sa réponse, ceux qui ont répondu
	 * d'abord. La remarque et les photos d'un critère qui les ouvre suivent la réponse.
	 */
	public function getDetail(Trial $eTrial, Variety $eVariety, Criterion $eCriterion, array $result, array $rows): \Panel {

		$total = count($rows);

		$figures = [];

		if($result['value'] !== NULL and $eCriterion['type'] !== Criterion::TEXT and $eCriterion['type'] !== Criterion::PHOTO) {
			$figures[] = [$this->getValue($eCriterion, $result), match($eCriterion['type']) {
				Criterion::DATE => s("Date médiane"),
				Criterion::BOOLEAN => s("Oui"),
				Criterion::CHOICE_SINGLE, Criterion::CHOICE_MULTIPLE => s("Le plus cité"),
				Criterion::RATING, Criterion::SYMPTOM, Criterion::NUMBER, Criterion::YIELD => s("Moyenne"),
			}];
		}

		$figures[] = [s("{answered} sur {total}", ['answered' => $result['answered'], 'total' => $total]), s("Répondants")];

		$h = \main\DesignUi::getFiguresLine(array_map(fn(array $figure) => \main\DesignUi::getFiguresLineItem($figure[0], $figure[1]), $figures));

		$answers = '';

		foreach($rows as $row) {
			$answers .= \main\DesignUi::getRow('div', '<span>'.$row['eParticipant']['user']->getName().'</span><div class="text-end">'.$this->getAnswer($eCriterion, $row).'</div>');
		}

		$h .= \main\DesignUi::getRows($answers);

		return new \Panel(
			id: 'panel-trial-detail',
			title: encode($eVariety['name']),
			subTitle: CriterionUi::getName($eCriterion),
			body: '<div class="util-stack">'.$h.'</div>'
		);

	}

	protected function getAnswer(Criterion $eCriterion, array $row): string {

		$answer = $row['answer'];
		$eValue = $row['eValue'];

		if($answer === NULL) {
			$h = '<span class="util-annotation">'.($row['notGrown'] ? s("Non cultivée") : s("Sans réponse")).'</span>';
		} else {
			$h = $this->getAnswerValue($eCriterion, $answer);
		}

		if($eValue->notEmpty() and $eValue['note'] !== NULL) {
			$h .= '<div class="util-annotation">'.\util\TextUi::multiline($eValue['note']).'</div>';
		}

		if($row['cPhoto']->notEmpty()) {
			$h .= $this->getPhotos($row['cPhoto']);
		}

		if($eValue->notEmpty() and $eValue->isCorrected()) {
			$h .= '<div class="util-annotation">'.s("Corrigée par l'équipe de l'essai").'</div>';
		}

		return $h;

	}

	// La réponse d'un participant, dans le type du critère : une photo n'a pas d'autre valeur qu'elle-même.
	protected function getAnswerValue(Criterion $eCriterion, mixed $answer): string {

		return match($eCriterion['type']) {
			Criterion::RATING => \main\DesignUi::getRating((float)$answer, NULL, compact: FALSE),
			// Un symptôme ne se lit jamais seul : « 3 » n'a de sens qu'avec son échelle.
			Criterion::SYMPTOM => s("{value} sur 5", '<b>'.$answer.'</b>'),
			Criterion::NUMBER, Criterion::YIELD => self::getMean($eCriterion, (float)$answer),
			Criterion::DATE => \util\DateUi::numeric($answer),
			Criterion::BOOLEAN => $answer ? s("Oui") : s("Non"),
			Criterion::CHOICE_SINGLE, Criterion::CHOICE_MULTIPLE => encode(self::getChoiceNames($eCriterion, $answer)),
			Criterion::TEXT => \util\TextUi::multiline($answer),
			Criterion::PHOTO => '',
		};

	}

	/**
	 * L'export : une ligne par variété, critère et participant, le nom tranché par
	 * `Participant::getName()` en texte brut, jamais une adresse.
	 */
	public function getExport(array $rows): array {

		$lines = [[
			s("Variété"),
			s("Critère"),
			s("Participant"),
			s("Valeur"),
			s("Unité"),
			s("Remarque"),
			s("Photos"),
			s("Non cultivée"),
			s("Corrigée par l'équipe"),
		]];

		foreach($rows as $row) {

			$eCriterion = $row['eCriterion'];
			$eValue = $row['eValue'];

			$answer = $row['answer'];

			// Une photo se compte dans sa colonne : sa valeur reste vide.
			if($answer === NULL or $eCriterion['type'] === Criterion::PHOTO) {
				$value = '';
			} else {
				$value = match($eCriterion['type']) {
					Criterion::RATING, Criterion::SYMPTOM => (string)$answer,
					Criterion::NUMBER, Criterion::YIELD => \util\TextUi::csvNumber((float)$answer, 2),
					Criterion::DATE => \util\DateUi::numeric($answer),
					Criterion::BOOLEAN => $answer ? s("Oui") : s("Non"),
					Criterion::CHOICE_SINGLE, Criterion::CHOICE_MULTIPLE => self::getChoiceNames($eCriterion, $answer),
					Criterion::TEXT => $answer,
				};
			}

			$unit = match($eCriterion['type']) {
				Criterion::NUMBER => (string)$eCriterion['unit'],
				Criterion::YIELD => match($eCriterion['yieldBasis']) {
					Criterion::SQUARE_METER => 'kg/m²',
					Criterion::PLANT => $eCriterion['trial']->isFruit() ? 'kg/arbre' : 'kg/plant',
				},
				Criterion::RATING, Criterion::SYMPTOM, Criterion::DATE, Criterion::BOOLEAN, Criterion::CHOICE_SINGLE, Criterion::CHOICE_MULTIPLE, Criterion::TEXT, Criterion::PHOTO => '',
			};

			$lines[] = [
				$row['eVariety']['name'],
				$eCriterion['overall'] ? s("Note globale") : $eCriterion['name'],
				$row['eParticipant']->getName(FALSE),
				$value,
				$unit,
				($eValue->notEmpty() and $eValue['note'] !== NULL) ? $eValue['note'] : '',
				$row['cPhoto']->count(),
				$row['notGrown'] ? s("Oui") : '',
				($eValue->notEmpty() and $eValue->isCorrected()) ? s("Oui") : '',
			];

		}

		return $lines;

	}

}
?>
