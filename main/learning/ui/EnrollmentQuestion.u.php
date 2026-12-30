<?php
namespace learning;

/**
 * Les questions qu'un réseau pose à l'inscription à ses formations, et celles de son questionnaire de
 * satisfaction : leur page dans l'onglet Formations du réseau, rangée à la poignée, le panneau d'une
 * question avec ses choix, et, sur l'éditeur d'une formation, une section par usage qui dit lesquelles
 * elle pose et, au questionnaire, en remplace pour elle seule. Le choix de celles qu'elle pose a son bloc
 * dans « Modifier les paramètres » (`CourseUi::updateParameters()`).
 */
class EnrollmentQuestionUi {

	public function __construct() {
		\Asset::css('learning', 'learning.css');
		\Asset::js('learning', 'learning.js');
	}

	public static function urlCommunity(\structure\Structure $eStructure, string $kind): string {

		return '/groupe/'.$eStructure['id'].'/formations/'.match($kind) {
			EnrollmentQuestion::ENROLLMENT => 'questions',
			EnrollmentQuestion::SURVEY => 'questionnaire',
		};

	}

	/**
	 * L'usage d'une question neuve voyage sur son adresse : sans lui, elle nait question d'inscription.
	 */
	protected static function urlCreate(string $kind): string {

		return '/learning/enrollmentQuestion:create?'.match($kind) {
			EnrollmentQuestion::ENROLLMENT => '',
			EnrollmentQuestion::SURVEY => 'kind='.EnrollmentQuestion::SURVEY.'&',
		};

	}

	public function getCommunityTitle(\structure\Structure $eStructure, \Collection $cEnrollmentQuestion, string $kind): string {

		$counter = $cEnrollmentQuestion->empty() ? '' : ' '.\main\DesignUi::getCounter($cEnrollmentQuestion->count());

		$title = match($kind) {
			EnrollmentQuestion::ENROLLMENT => s("Questions d'inscription"),
			EnrollmentQuestion::SURVEY => s("Questionnaire de satisfaction"),
		};

		return \main\DesignUi::getPageHeader(
			$title.$counter,
			back: '/groupe/'.$eStructure['id'].'/formations',
			create: \main\DesignUi::getCreateButton(self::urlCreate($kind).'community='.$eStructure['id'], s("Ajouter une question")),
			backLabel: s("Formations")
		);

	}

	/**
	 * Le texte que le réseau place en tête de chaque questionnaire, au-dessus de ses questions. Seule
	 * une formation datée a un questionnaire (`Course::acceptSurvey()`) : le bandeau le dit, pour qu'un
	 * réseau qui n'a que des formations en ligne n'écrive pas des questions qui ne partiront jamais.
	 */
	public function getSurveyIntro(\structure\Structure $eStructure, \structure\Community $eCommunity): string {

		$h = '<div class="util-block-info mb-2">'.s("Ces questions partent dans le questionnaire que vous envoyez aux participants d'une date de formation. Une formation en ligne n'a pas de questionnaire.").'</div>';

		$h .= \main\DesignUi::getTitle('h3', s("Texte d'introduction"), '<div><a href="/learning/community:updateSurveyIntro?id='.$eStructure['id'].'" class="btn btn-outline-primary">'.\Asset::icon('pencil').' '.s("Modifier").'</a></div>');

		if($eCommunity['learningSurveyIntro'] === NULL) {
			$h .= '<div class="util-card mb-2"><span class="util-empty">'.s("Aucun texte").'</span></div>';
		} else {
			$h .= '<div class="util-card mb-2">'.new \editor\EditorUi()->value($eCommunity['learningSurveyIntro']).'</div>';
		}

		$h .= '<h3>'.s("Questions").'</h3>';

		return $h;

	}

	public function updateSurveyIntro(\structure\Structure $eStructure, \structure\Community $eCommunity): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/learning/community:doUpdateSurveyIntro');

			$h .= $form->hidden('id', $eStructure);

			$h .= $form->dynamicGroup($eCommunity, 'learningSurveyIntro', function(\PropertyDescriber $d) {
				$d->after = \util\FormUi::info(s("À l'envoi, NOM_DE_LA_FORMATION est remplacé par le nom de la formation et XX/XX/XXXX par sa date de début."));
			});

			$h .= $form->group(content: $form->submit(s("Enregistrer")));

		$h .= $form->close();

		return new \Panel(
			id: 'panel-learning-survey-intro',
			title: s("Texte d'introduction"),
			subTitle: encode($eStructure['name']),
			body: $h
		);

	}

	/**
	 * Le rappel de ce que le produit demande déjà évite qu'un réseau ne le redemande dans une question.
	 * Le numéro se réécrit après un déplacement (`MainSort.renumber()`).
	 *
	 * Le rang entier ouvre le panneau de la question, qui porte aussi sa suppression : son seul autre geste
	 * est la poignée, qui passe au-dessus du lien. Sous 768 px, il se lit en bloc (util-table-stack-line) :
	 * la question, puis son type et ses choix en une phrase.
	 */
	public function getList(\structure\Structure $eStructure, \Collection $cEnrollmentQuestion, string $kind): string {

		$h = match($kind) {
			EnrollmentQuestion::ENROLLMENT => '<div class="util-block-info mb-2">'.s("Le formulaire d'inscription demande déjà le prénom, le nom, l'adresse e-mail et la structure, puis, selon le financement et le prix de la place, le numéro de téléphone, la date de naissance, le sexe, l'adresse postale et le statut professionnel.").'</div>',
			EnrollmentQuestion::SURVEY => '',
		};

		if($cEnrollmentQuestion->empty()) {
			return $h.\main\DesignUi::getBlockEmpty(s("Aucune question"));
		}

		$h .= '<div class="util-table util-table-bordered util-table-stack util-table-stack-line util-list-cards learning-table-enrollment-question" '.\main\SortUi::getAttributes('/learning/enrollmentQuestion:doUpdatePositions').' post-community="'.$eStructure['id'].'" post-kind="'.$kind.'">';

			$h .= '<div class="util-table-head">';
				$h .= '<div></div>';
				$h .= '<div>'.self::p('label')->label.'</div>';
				$h .= '<div>'.self::p('type')->label.'</div>';
				$h .= '<div>'.s("Choix").'</div>';
				$h .= '<div></div>';
			$h .= '</div>';

			$number = 0;

			foreach($cEnrollmentQuestion as $eEnrollmentQuestion) {

				$number++;

				// Une question sans choix n'a qu'un tiret dans sa colonne, que la phrase du téléphone tait.
				$choices = ($eEnrollmentQuestion->hasChoices() or $eEnrollmentQuestion->isScale())
					? '<div class="util-table-stack-line-value color-muted">'.$this->getChoicesSummary($eEnrollmentQuestion).'</div>'
					: '<div class="hide-sm-down"><span class="util-empty">—</span></div>';

				$h .= '<div class="util-table-row util-table-row-open util-table-stack-lead" data-sort-id="'.$eEnrollmentQuestion['id'].'">';
					$h .= '<div class="learning-enrollment-question-handle">'.\main\DesignUi::getDragHandle().'</div>';
					$h .= '<div>';
						$h .= '<a href="'.self::urlUpdate($eEnrollmentQuestion).'"><span data-sort-number="question">'.$number.'</span>. '.encode($eEnrollmentQuestion['label']).'</a>';
						// Le questionnaire de satisfaction ne marque pas ses questions facultatives (décidé le 2026-12-02).
						if($kind === EnrollmentQuestion::ENROLLMENT and $eEnrollmentQuestion['required'] === FALSE) {
							$h .= ' <span class="util-annotation">'.s("facultative").'</span>';
						}
					$h .= '</div>';
					$h .= '<div class="util-table-stack-line-value color-muted">'.self::p('type')->values[$eEnrollmentQuestion['type']].'</div>';
					$h .= $choices;
					$h .= '<div class="text-end util-table-stack-action"><a href="'.self::urlUpdate($eEnrollmentQuestion).'">'.\Asset::icon('pencil').'</a></div>';
				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les choix, « Autre » compris, ou les deux bouts d'une échelle.
	 */
	protected function getChoicesSummary(EnrollmentQuestion $eEnrollmentQuestion): string {

		if($eEnrollmentQuestion->isScale()) {
			return s("1 {low}, 5 {high}", ['low' => encode($eEnrollmentQuestion['scaleLow']), 'high' => encode($eEnrollmentQuestion['scaleHigh'])]);
		}

		$choices = array_map(encode(...), $eEnrollmentQuestion['cEnrollmentChoice']->getColumn('label'));

		if($eEnrollmentQuestion['other']) {
			$choices[] = s("Autre (à préciser)");
		}

		return implode(', ', $choices);

	}

	public static function urlUpdate(EnrollmentQuestion $eEnrollmentQuestion): string {
		return '/learning/enrollmentQuestion:update?id='.$eEnrollmentQuestion['id'];
	}

	public static function getCourseCreate(Course $eCourse, string $kind): string {
		return '<a href="'.self::urlCreate($kind).'course='.$eCourse['id'].'" class="btn btn-outline-primary">'.\Asset::icon('plus-circle').' '.s("Ajouter une question").'</a>';
	}

	/**
	 * Une question supprimée n'est plus posée, et ses réponses restent sur les inscriptions qui l'ont
	 * reçue (`EnrollmentQuestionLib::delete()`) : la confirmation le dit. Au questionnaire, elles
	 * restent sur les dates où il est parti. Supprimer une remplaçante rend à la formation la question
	 * du réseau.
	 */
	protected function getDelete(EnrollmentQuestion $eEnrollmentQuestion, string $origin): string {

		if($eEnrollmentQuestion->isReplacement()) {
			$label = s("Reprendre la question du réseau");
			$confirm = s("Reprendre la question du réseau ? La version modifiée pour cette formation sera supprimée.");
		} else {
			$label = s("Supprimer la question");
			$confirm = $eEnrollmentQuestion->isSurvey()
				? s("Supprimer cette question ? Les réponses déjà reçues restent sur les dates où le questionnaire est parti.")
				: s("Supprimer cette question ? Les réponses déjà reçues restent sur les inscriptions.");
		}

		return '<a data-ajax="/learning/enrollmentQuestion:doDelete" post-id="'.$eEnrollmentQuestion['id'].'"'.($origin === '' ? '' : ' post-origin="'.$origin.'"').' class="btn btn-outline-primary" data-confirm="'.$confirm.'" data-waiter>'.$label.'</a>';

	}

	/**
	 * La section de l'éditeur d'une formation de réseau, préparée par `EnrollmentQuestionLib::fillByCourse()` :
	 * combien de questions du réseau elle pose, lesquelles elle écarte, et les siennes.
	 */
	public function getCourseSection(Course $eCourse): string {

		$eCourse->expects(['community', 'cEnrollmentQuestionCommunity', 'cEnrollmentQuestionExcluded', 'questionsPosed', 'cEnrollmentQuestionCourse']);

		$cEnrollmentQuestionCommunity = $eCourse['cEnrollmentQuestionCommunity'];
		$cEnrollmentQuestionCourse = $eCourse['cEnrollmentQuestionCourse'];

		$h = \main\DesignUi::getTitle(
			'h3',
			s("Questions à l'inscription"),
			self::getCourseCreate($eCourse, EnrollmentQuestion::ENROLLMENT),
			'mt-2'
		);

		$empty = '<span class="util-empty">'.s("Aucune").'</span>';

		if($cEnrollmentQuestionCommunity->empty()) {
			$community = $empty;
		} else {

			$community = $this->getCourseCount($eCourse['questionsPosed'], $cEnrollmentQuestionCommunity);

			if($eCourse['questionsPosed'] !== []) {
				foreach($eCourse['cEnrollmentQuestionExcluded'] as $eEnrollmentQuestion) {
					$community .= $this->getCourseExcluded($eEnrollmentQuestion);
				}
			}

		}

		$h .= CourseUi::getFicheTable([
			s("Questions du réseau {value}", encode($eCourse['community']['name'])) => $community,
			s("Questions de la formation") => $this->getCourseOwn($eCourse['cEnrollmentQuestionCourse']),
		]);

		return $h;

	}

	/**
	 * La section du questionnaire de satisfaction, sous celle de l'inscription, préparée par
	 * `EnrollmentQuestionLib::fillSurveyByCourse()`. Les questions du réseau que la formation pose se
	 * listent ici, chacune avec son crayon, et non dans le formulaire des paramètres, où l'ouvrir
	 * perdrait la saisie en cours.
	 */
	public function getCourseSurveySection(Course $eCourse): string {

		$eCourse->expects(['community', 'cEnrollmentQuestionSurveyCommunity', 'cEnrollmentQuestionSurveyExcluded', 'questionsSurveyPosed', 'cEnrollmentQuestionSurveyCourse', 'cEnrollmentQuestionSurveyReplacement']);

		$cEnrollmentQuestionCommunity = $eCourse['cEnrollmentQuestionSurveyCommunity'];

		$h = \main\DesignUi::getTitle(
			'h3',
			s("Questionnaire de satisfaction"),
			self::getCourseCreate($eCourse, EnrollmentQuestion::SURVEY),
			'mt-2'
		);

		if($cEnrollmentQuestionCommunity->empty()) {
			$community = '<span class="util-empty">'.s("Aucune").'</span>';
		} else {

			$community = $this->getCourseCount($eCourse['questionsSurveyPosed'], $cEnrollmentQuestionCommunity);
			$community .= $this->getCourseSurveyPosed($eCourse);

		}

		$h .= CourseUi::getFicheTable([
			s("Questions du réseau {value}", encode($eCourse['community']['name'])) => $community,
			s("Questions de la formation") => $this->getCourseOwn($eCourse['cEnrollmentQuestionSurveyCourse']),
		]);

		return $h;

	}

	/**
	 * Combien de questions du réseau la formation pose. Quand elle n'en pose aucune, cette phrase dit tout,
	 * et les questions écartées ne sont pas citées une à une.
	 */
	protected function getCourseCount(array $questionsPosed, \Collection $cEnrollmentQuestionCommunity): string {

		$total = $cEnrollmentQuestionCommunity->count();

		if($questionsPosed === []) {
			return s("Aucune question posée sur {value}", $total);
		}

		return p("{value} question posée sur {total}", "{value} questions posées sur {total}", count($questionsPosed), ['total' => $total]);

	}

	protected function getCourseExcluded(EnrollmentQuestion $eEnrollmentQuestion): string {
		return '<div class="util-annotation">'.s("« {value} » n'est pas posée", encode($eEnrollmentQuestion['label'])).'</div>';
	}

	/**
	 * Les questions du questionnaire du réseau que la formation écarte, puis celles qu'elle pose, chacune
	 * sous le libellé que la formation lui a donné. Une question posée a son crayon, qui la modifie pour cette formation seule : la première
	 * fois, il ouvre une remplaçante qui part de la question du réseau.
	 */
	protected function getCourseSurveyPosed(Course $eCourse): string {

		if($eCourse['questionsSurveyPosed'] === []) {
			return '';
		}

		// L'enveloppe : une fiche met en ligne les blocs enfants directs de sa valeur (component.css). Les
		// questions écartées y sont aussi, sans quoi la liste passe à leur suite et perd sa largeur.
		$h = '<div>';
			$h .= '<div class="util-stack util-stack-xs">';

				foreach($eCourse['cEnrollmentQuestionSurveyExcluded'] as $eEnrollmentQuestion) {
					$h .= $this->getCourseExcluded($this->getCourseSurveyQuestion($eCourse, $eEnrollmentQuestion));
				}

				$h .= '<div class="util-annotation">'.s("Une question modifiée ici ne change que pour cette formation.").'</div>';

				foreach($eCourse['cEnrollmentQuestionSurveyCommunity'] as $eEnrollmentQuestion) {

					if(in_array($eEnrollmentQuestion['id'], $eCourse['questionsSurveyPosed'], TRUE) === FALSE) {
						continue;
					}

					if($eCourse['cEnrollmentQuestionSurveyReplacement']->offsetExists($eEnrollmentQuestion['id'])) {
						$url = self::urlUpdate($eCourse['cEnrollmentQuestionSurveyReplacement'][$eEnrollmentQuestion['id']]);
					} else {
						$url = self::urlCreate(EnrollmentQuestion::SURVEY).'course='.$eCourse['id'].'&replaces='.$eEnrollmentQuestion['id'];
					}

					$h .= '<div class="learning-course-survey-question">';
						$h .= '<div class="learning-course-survey-question-label">'.$this->getCourseSurveyLabel($eCourse, $eEnrollmentQuestion).'</div>';
						$h .= '<a href="'.$url.'" class="btn btn-only-icon btn-sm btn-outline-primary">'.\Asset::icon('pencil').'</a>';
					$h .= '</div>';

				}

			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	/** La remplaçante d'une question du questionnaire du réseau, ou la question quand la formation ne l'a pas modifiée. */
	protected function getCourseSurveyQuestion(Course $eCourse, EnrollmentQuestion $eEnrollmentQuestion): EnrollmentQuestion {

		$cEnrollmentQuestionReplacement = $eCourse['cEnrollmentQuestionSurveyReplacement'];

		return $cEnrollmentQuestionReplacement->offsetExists($eEnrollmentQuestion['id']) ? $cEnrollmentQuestionReplacement[$eEnrollmentQuestion['id']] : $eEnrollmentQuestion;

	}

	/** Une question du questionnaire du réseau, sous le libellé que la formation lui a donné. */
	protected function getCourseSurveyLabel(Course $eCourse, EnrollmentQuestion $eEnrollmentQuestion): string {

		$eEnrollmentQuestionShown = $this->getCourseSurveyQuestion($eCourse, $eEnrollmentQuestion);

		return encode($eEnrollmentQuestionShown['label']).($eEnrollmentQuestionShown->isReplacement() ? ' <span class="util-annotation">'.s("modifiée pour cette formation").'</span>' : '');

	}

	/**
	 * Les questions propres à la formation, chacune avec son crayon, dans la section de l'éditeur.
	 */
	public function getCourseOwn(\Collection $cEnrollmentQuestion): string {

		if($cEnrollmentQuestion->empty()) {
			return '<span class="util-empty">'.s("Aucune").'</span>';
		}

		// L'enveloppe : une fiche met en ligne les blocs enfants directs de sa valeur (component.css), et le
		// crayon tombait sous le texte.
		$h = '<div>';

			foreach($cEnrollmentQuestion as $eEnrollmentQuestion) {
				$h .= '<div class="flex-justify-space-between flex-align-center">';
					$h .= '<div>';
						$h .= encode($eEnrollmentQuestion['label']);
						$h .= '<div class="util-annotation">'.self::p('type')->values[$eEnrollmentQuestion['type']].'</div>';
					$h .= '</div>';
					$h .= '<a href="'.self::urlUpdate($eEnrollmentQuestion).'" class="btn btn-only-icon btn-sm btn-outline-primary">'.\Asset::icon('pencil').'</a>';
				$h .= '</div>';
			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les questions du réseau que la formation pose, cochées, dans « Modifier les paramètres ». Une case
	 * décochée ne poste rien : `questionsShown` donne les questions que le formulaire montre, et celles
	 * qui manquent parmi les cochées sont écartées (`EnrollmentQuestionExclusionLib::synchronizeByCourse()`).
	 */
	public function getCourseFields(\util\FormUi $form, Course $eCourse): string {

		$eCourse->expects(['cEnrollmentQuestionCommunity', 'questionsPosed']);

		return $this->getCourseShown($form, 'questionsShown[]', $eCourse['cEnrollmentQuestionCommunity']).$form->group(
			s("Questions du réseau à poser"),
			$form->checkboxes(
				'questions[]',
				array_map(encode(...), $eCourse['cEnrollmentQuestionCommunity']->getColumn('label', 'id')),
				$eCourse['questionsPosed'],
				['all' => FALSE]
			),
			['data-wrapper' => 'questions']
		);

	}

	/**
	 * Les questions du questionnaire du réseau, sous leur propre nom, chacune sous le libellé que la
	 * formation lui a donné. Une question se modifie depuis sa section de l'éditeur
	 * (`getCourseSurveyPosed()`).
	 */
	public function getCourseSurveyFields(\util\FormUi $form, Course $eCourse): string {

		$eCourse->expects(['cEnrollmentQuestionSurveyCommunity', 'questionsSurveyPosed', 'cEnrollmentQuestionSurveyReplacement']);

		$values = [];

		foreach($eCourse['cEnrollmentQuestionSurveyCommunity'] as $eEnrollmentQuestion) {
			$values[$eEnrollmentQuestion['id']] = $this->getCourseSurveyLabel($eCourse, $eEnrollmentQuestion);
		}

		return $this->getCourseShown($form, 'questionsSurveyShown[]', $eCourse['cEnrollmentQuestionSurveyCommunity']).$form->group(
			s("Questions du réseau à poser"),
			$form->checkboxes('questionsSurvey[]', $values, $eCourse['questionsSurveyPosed'], ['all' => FALSE]),
			['data-wrapper' => 'questionsSurvey']
		);

	}

	/**
	 * Un champ caché par question montrée, cochée ou non : une question que le réseau ajoute pendant que
	 * le formulaire est ouvert n'y est pas, et l'enregistrement ne l'écarte pas.
	 */
	protected function getCourseShown(\util\FormUi $form, string $name, \Collection $cEnrollmentQuestion): string {

		$h = '';

		foreach($cEnrollmentQuestion as $eEnrollmentQuestion) {
			$h .= $form->hidden($name, $eEnrollmentQuestion);
		}

		return $h;

	}

	public function create(EnrollmentQuestion $eEnrollmentQuestion): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/learning/enrollmentQuestion:doCreate');

			$h .= $form->hidden('kind', $eEnrollmentQuestion['kind']);

			if($eEnrollmentQuestion->isCourse()) {
				$h .= $form->hidden('course', $eEnrollmentQuestion['course']);
			} else {
				$h .= $form->hidden('community', $eEnrollmentQuestion['community']);
			}

			if($eEnrollmentQuestion->isReplacement()) {
				$h .= $form->hidden('replaces', $eEnrollmentQuestion['replaces']);
			}

			$h .= $this->getFields($form, $eEnrollmentQuestion);

			$h .= $form->group(content: $form->submit($eEnrollmentQuestion->isReplacement() ? s("Enregistrer") : s("Ajouter la question")));

		$h .= $form->close();

		$h .= $this->getChoiceTemplate($form);

		return new \Panel(
			id: 'panel-learning-enrollment-question',
			title: $eEnrollmentQuestion->isReplacement() ? s("Modifier pour cette formation") : s("Ajouter une question"),
			subTitle: $this->getPanelSubtitle($eEnrollmentQuestion),
			body: $h
		);

	}

	public function update(EnrollmentQuestion $eEnrollmentQuestion, string $origin = ''): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/learning/enrollmentQuestion:doUpdate');

			$h .= $form->hidden('id', $eEnrollmentQuestion);
			$h .= $form->hidden('origin', $origin);

			$h .= $this->getFields($form, $eEnrollmentQuestion);

			// Reprendre la question du réseau est l'autre issue du même formulaire, pas une suppression à
			// tenir à l'écart.
			$h .= $form->group(content: $eEnrollmentQuestion->isReplacement()
				? '<div class="flex-buttons">'.$form->submit(s("Enregistrer")).$this->getDelete($eEnrollmentQuestion, $origin).'</div>'
				: \main\DesignUi::getActionBar($form->submit(s("Enregistrer")), $this->getDelete($eEnrollmentQuestion, $origin)));

		$h .= $form->close();

		$h .= $this->getChoiceTemplate($form);

		return new \Panel(
			id: 'panel-learning-enrollment-question',
			title: $eEnrollmentQuestion->isReplacement() ? s("Modifier pour cette formation") : s("Modifier la question"),
			subTitle: $this->getPanelSubtitle($eEnrollmentQuestion),
			body: $h
		);

	}

	protected function getPanelSubtitle(EnrollmentQuestion $eEnrollmentQuestion): string {

		return $eEnrollmentQuestion->isCourse()
			? encode($eEnrollmentQuestion['course']['name'])
			: encode($eEnrollmentQuestion['community']['name']);

	}

	/**
	 * Le type d'une question répondue se lit sans se changer (`EnrollmentQuestionLib::getPropertiesUpdate()`).
	 * Les choix ne se montrent qu'à une question à choix, mais restent dans le formulaire sous les
	 * autres types : revenir au choix unique retrouve ceux qu'on avait écrits, et le serveur ignore
	 * les choix d'une question qui n'en a pas (`EnrollmentChoiceLib::buildForQuestion()`).
	 */
	protected function getFields(\util\FormUi $form, EnrollmentQuestion $eEnrollmentQuestion): string {

		$eEnrollmentQuestion->expects(['kind', 'answered', 'cEnrollmentChoice']);

		// Une remplaçante rappelle ce que le réseau demande à sa place, dès que son libellé s'en écarte.
		if(
			$eEnrollmentQuestion->isReplacement() and
			$eEnrollmentQuestion['label'] !== $eEnrollmentQuestion['replaces']['label']
		) {
			$h = $form->dynamicGroup($eEnrollmentQuestion, 'label*', function(\PropertyDescriber $d) use($eEnrollmentQuestion) {
				$d->labelAfter = \util\FormUi::info(s("Le réseau pose « {value} »", encode($eEnrollmentQuestion['replaces']['label'])));
			});
		} else {
			$h = $form->dynamicGroup($eEnrollmentQuestion, 'label*');
		}

		if($eEnrollmentQuestion->isReplacement()) {
			$h .= $form->group(
				self::p('type')->label,
				self::p('type')->values[$eEnrollmentQuestion['type']]
			);
		} else if($eEnrollmentQuestion['answered']) {
			$h .= $form->group(
				self::p('type')->label.\util\FormUi::asterisk().\util\FormUi::info($eEnrollmentQuestion->isSurvey() ? s("Le type n'est plus modifiable une fois que le questionnaire est parti.") : s("Le type n'est plus modifiable une fois qu'une personne a répondu.")),
				self::p('type')->values[$eEnrollmentQuestion['type']]
			);
		} else {
			$h .= $form->dynamicGroup($eEnrollmentQuestion, 'type*', function(\PropertyDescriber $d) use($eEnrollmentQuestion) {
				$types = EnrollmentQuestion::getTypes($eEnrollmentQuestion['kind']);
				$d->values = array_combine($types, array_map(fn(string $type) => $d->values[$type], $types));
			});
		}

		$h .= $form->group(
			s("Choix").\util\FormUi::asterisk(),
			$this->getChoices($form, $eEnrollmentQuestion),
			[
				'data-wrapper' => 'choices',
				'class' => $eEnrollmentQuestion->hasChoices() ? '' : 'hide',
			]
		);

		if($eEnrollmentQuestion->isSurvey()) {

			$h .= $form->group(
				s("Les deux bouts de l'échelle").\util\FormUi::asterisk(),
				'<div class="learning-enrollment-question-scale">'.
					$form->inputGroup($form->addon('1').$form->dynamicField($eEnrollmentQuestion, 'scaleLow')).
					$form->inputGroup($form->addon('5').$form->dynamicField($eEnrollmentQuestion, 'scaleHigh')).
				'</div>'.
				\util\FormUi::info(s("1 est la réponse la plus basse, 5 la plus haute.")),
				[
					'data-wrapper' => 'scaleLow scaleHigh',
					'class' => $eEnrollmentQuestion->isScale() ? '' : 'hide',
				]
			);

			$h .= $form->dynamicGroup($eEnrollmentQuestion, 'other', function(\PropertyDescriber $d) use($eEnrollmentQuestion) {
				$d->group = ['class' => ($eEnrollmentQuestion['type'] === EnrollmentQuestion::SINGLE) ? '' : 'hide'];
			});

		}

		$h .= $form->dynamicGroup($eEnrollmentQuestion, 'required');

		return $h;

	}

	/**
	 * Les choix, rangés à la poignée : l'ordre posté est celui du formulaire d'inscription.
	 */
	protected function getChoices(\util\FormUi $form, EnrollmentQuestion $eEnrollmentQuestion): string {

		$cEnrollmentChoice = $eEnrollmentQuestion['cEnrollmentChoice'];

		$h = '<div class="util-table util-table-bordered learning-table-enrollment-choice" '.\main\FormRowsUi::getAttributes().'>';

			$index = 0;

			foreach($cEnrollmentChoice as $eEnrollmentChoice) {
				$h .= $this->getChoice($form, $eEnrollmentChoice, (string)$index++);
			}

		$h .= '</div>';

		$h .= \main\FormRowsUi::getAdd('#learning-enrollment-choice-template', $index, EnrollmentQuestion::CHOICES_MAX, s("Ajouter un choix"));

		return $h;

	}

	/**
	 * Hors du formulaire : un `<template>` n'appartient à aucun formulaire, et sa ligne ne poste rien
	 * tant qu'elle n'a pas été posée dans la liste.
	 */
	protected function getChoiceTemplate(\util\FormUi $form): string {
		return '<template id="learning-enrollment-choice-template">'.$this->getChoice($form, new EnrollmentChoice(['label' => NULL]), '{index}').'</template>';
	}

	/**
	 * Chaque champ porte un id tiré du rang : `FormUi` en tirerait un au hasard, que le modèle
	 * recopierait tel quel à chaque choix ajouté.
	 */
	protected function getChoice(\util\FormUi $form, EnrollmentChoice $eEnrollmentChoice, string $index): string {

		$h = '<div class="util-table-row" data-form-row>';

			$h .= '<div>'.\main\DesignUi::getDragHandle().'</div>';

			$h .= '<div data-wrapper="label['.$index.']">';
				$h .= $form->hidden('choices[id]['.$index.']', $eEnrollmentChoice->exists() ? $eEnrollmentChoice['id'] : NULL, ['id' => 'learning-enrollment-choice-'.$index.'-id']);
				$h .= $form->text('choices[label]['.$index.']', $eEnrollmentChoice['label'], ['id' => 'learning-enrollment-choice-'.$index.'-label']);
			$h .= '</div>';

			$h .= '<div>';
				$h .= '<a onclick="MainFormRows.remove(this)" class="btn btn-only-icon btn-sm btn-outline-danger">'.\Asset::icon('x-lg').'</a>';
			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	public static function p(string $property): \PropertyDescriber {

		$d = EnrollmentQuestion::model()->describer($property, [
			'label' => s("Question"),
			'type' => s("Type"),
			'other' => s("Choix « Autre », à préciser"),
			'required' => s("Réponse obligatoire"),
		]);

		switch($property) {

			case 'type' :
				$d->field = 'radio';
				$d->values = [
					EnrollmentQuestion::TEXT => s("Réponse courte"),
					EnrollmentQuestion::DATE => s("Date"),
					EnrollmentQuestion::SINGLE => s("Choix unique"),
					EnrollmentQuestion::MULTIPLE => s("Choix multiples"),
					EnrollmentQuestion::YES_NO => s("Oui / non"),
					EnrollmentQuestion::CHECK => s("Case à cocher"),
					EnrollmentQuestion::LONG => s("Réponse longue"),
					EnrollmentQuestion::SCALE => s("Échelle de 1 à 5"),
				];
				$d->attributes = ['columns' => 2, 'onchange' => 'LearningEnrollmentQuestion.changeType(this)'];
				$d->required = TRUE;
				break;

			case 'required' :
			case 'other' :
				$d->field = 'yesNo';
				break;

		}

		return $d;

	}

}
?>
