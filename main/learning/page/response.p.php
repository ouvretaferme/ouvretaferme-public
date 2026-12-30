<?php
/**
 * Le quiz d'une leçon, du côté du lecteur : l'envoi d'une tentative, et le quiz rendu vierge pour
 * la suivante.
 *
 * Les deux gestes répondent par la section du quiz et laissent le défilement où il est : le
 * résultat et ses boutons se rendent en pied du quiz, à la place du bouton qui vient d'être pressé
 * (`QuizUi::get()`).
 *
 * La section dit le geste qui reste par `ProgressUi::getFollow()`, d'où la même préparation que la
 * lecture de la leçon (`lesson.p.php`), bornée à ce que le lecteur inscrit voit : les deux routes demandent
 * une inscription, que le premier envoi fait naître pour une personne confirmée à une date
 * (`EnrollmentLib::prepareByQuiz()`), et `cStructure` ne sert qu'au bouton qui la propose.
 *
 * Les deux valident `canAnswer` : le quiz d'une formation datée est fermé côté serveur, et non
 * seulement à l'écran, avant son ouverture et à qui n'est pas confirmé à une date.
 *
 * Arrivé par le lien d'un module, le quiz poste son jeton (`QuizUi::get()`), qui borne la colonne
 * et la progression au module comme la leçon (`lesson.p.php`). Il ne sert qu'au rendu : chaque
 * route juge le compte, la lecture et l'inscription avant de le lire, comme sans lui.
 */
$getModule = function(\learning\Lesson $eLesson, string $token): \learning\Chapter {

	if($token === '') {
		return new \learning\Chapter();
	}

	$eChapterModule = \learning\ChapterLib::getByToken($token);

	if(
		$eChapterModule->empty() or
		$eChapterModule->acceptModule() === FALSE or
		$eLesson['chapter']->is($eChapterModule) === FALSE
	) {
		throw new NotExistsAction();
	}

	return $eChapterModule;

};

$load = function($data, bool $retry) {

	$eUser = \user\ConnectionLib::getOnline();

	$data->eCourse = $data->eLesson['course'];

	$data->cChapter = \learning\ChapterLib::getByCourse($data->eCourse);
	\learning\ChapterLib::locate($data->cChapter, $data->eLesson);

	if($data->eChapterModule->notEmpty()) {
		$data->cChapter = $data->cChapter->find(fn(\learning\Chapter $eChapter) => $eChapter->is($data->eChapterModule));
	}

	$data->eCourse['lessons'] = \learning\ChapterLib::countLessons($data->cChapter);
	$data->eCourse['canProgress'] = $data->eCourse->canProgress();
	$data->eCourse['acceptEnrollment'] = FALSE;
	$data->eCourse['eShare'] = \learning\ShareLib::getWindowByUserAndCourse($eUser, $data->eCourse);

	$data->cProgress = \learning\ProgressLib::getDoneByUserAndCourse($eUser, $data->eCourse);

	if($data->eChapterModule->notEmpty()) {
		$data->cProgress = $data->cProgress->find(fn(\learning\Progress $eProgress) => \learning\ChapterLib::findLesson($data->cChapter, $eProgress['lesson']['id'])->notEmpty());
	}

	$data->cStructure = new Collection();

	\learning\ResponseLib::fillQuiz($eUser, $data->eLesson, $retry);

};

new Page(function($data) {

		\user\ConnectionLib::checkLogged();

	})
	/**
	 * Un quiz sans question ne se tente pas : sous une formation publiée, `Lesson::validation.questioned`
	 * et `QuestionLib::delete()` empêchent d'y arriver, et le formulaire n'a alors rien à envoyer.
	 *
	 * Le quiz retiré ou changé par l'équipe pendant que la personne y répond se dit par une phrase. Le retrait se
	 * juge avant l'inscription que l'envoi ferait naître : sans quiz, `EnrollmentLib::prepareByQuiz()` n'en rend
	 * aucune, et la personne serait refusée par son droit.
	 */
	->post('doAnswer', function($data) use($getModule, $load) {

		$data->eLesson = \learning\LessonLib::getById(POST('lesson'))->validate('assertRead', 'canAnswer');

		if($data->eLesson->acceptAnswer() === FALSE) {
			throw new FailAction('learning\Response::lesson.enrollment');
		}

		$eUser = \user\ConnectionLib::getOnline();

		$data->eEnrollment = \learning\EnrollmentLib::getByUserAndCourse($eUser, $data->eLesson['course']);

		$isFirst = $data->eEnrollment->empty();

		if($isFirst) {
			$data->eEnrollment = \learning\EnrollmentLib::prepareByQuiz($eUser, $data->eLesson);
		}

		if($data->eLesson['course']->canFollow($data->eEnrollment) === FALSE) {
			throw new NotAllowedAction();
		}

		$data->eChapterModule = $getModule($data->eLesson, POST('token'));

		$cQuestion = \learning\QuestionLib::getByLesson($data->eLesson);

		if($cQuestion->empty()) {
			throw new NotExpectedAction('Quiz without question');
		}

		$fw = new FailWatch();

		$answers = \learning\ResponseLib::buildAnswers($cQuestion, POST('answer', 'array', []));

		$fw->validate();

		\learning\ResponseLib::answer($data->eEnrollment, $data->eLesson, $cQuestion, $answers);

		$fw->validate();

		if($isFirst) {
			$data->eEnrollment = \learning\EnrollmentLib::getByUserAndCourse($eUser, $data->eLesson['course']);
		}

		$load($data, retry: FALSE);

		$data->passed = $data->cProgress->offsetExists($data->eLesson['id']);

		// Réussie, la leçon redessine aussi la colonne, qui la coche et compte une leçon suivie de plus,
		// et pose la fin de la formation si c'était la dernière à suivre (`view/response.v.php`). L'envoi
		// qui inscrit la redessine aussi, qui n'avait encore ni progression ni leçon à cocher. Elle se
		// prépare comme à l'ouverture de la leçon.
		$data->withSide = (
			$isFirst or
			$data->passed
		);

		if($data->withSide) {
			\learning\LessonLib::fillWritten($data->eCourse, $data->cChapter, $data->cProgress, $data->eLesson);
			\learning\LessonLib::fillEnd($data->eCourse, $data->eEnrollment, $data->eChapterModule, $eUser);
			\learning\ProgressLib::fillStarted($eUser, new Collection([$data->eCourse]));
			$data->eCourse['canFollow'] = $data->eCourse->canFollow($data->eEnrollment);
		}

		throw new ViewAction($data);

	})
	->get('retry', function($data) use($getModule, $load) {

		$data->eLesson = \learning\LessonLib::getById(GET('lesson'))->validate('assertRead', 'canAnswer', 'acceptAnswer');

		$data->eEnrollment = \learning\EnrollmentLib::getByUserAndCourse(\user\ConnectionLib::getOnline(), $data->eLesson['course']);

		if($data->eLesson['course']->canFollow($data->eEnrollment) === FALSE) {
			throw new NotAllowedAction();
		}

		$data->eChapterModule = $getModule($data->eLesson, GET('token'));

		$load($data, retry: TRUE);

		throw new ViewAction($data);

	});
?>
