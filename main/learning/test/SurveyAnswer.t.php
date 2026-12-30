<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * La réponse au questionnaire de satisfaction par le lien de l'e-mail : seule une ligne qui l'a reçu
 * y répond, une fois, tant qu'il est ouvert ; la réponse ne porte ni personne ni heure, et les champs
 * postés ne vont pas au journal des erreurs, qui garde l'adresse et son jeton.
 *
 * Toutes les adresses sont en `example.org`, que `MailSetting::$devSendOnly` ne porte pas.
 *
 * Lancement : dev/test package=learning file=SurveyAnswer
 */
class SurveyAnswerTest extends LearningDateFixtureTest {

	/**
	 * Une réponse par question, construite sur les questions copiées : l'échelle telle quelle, un
	 * choix par son libellé copié, des choix multiples dans l'ordre de la copie, une question
	 * facultative laissée vide sans réponse. La ligne retient qu'elle a répondu, et le lien rouvert le
	 * dit sans reposer le formulaire.
	 */
	public function testAnswer(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment, $questions] = $this->prepareSurveySent();

		$this->actAs(new \user\User());

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->getUrl($eDateEnrollment).'/:doSurvey', [
			'survey' => [
				$questions['échelle'] => '4',
				$questions['choix'] => '1',
				$questions['multiple'] => ['2', '0'],
			],
			'surveyOther' => [
				$questions['choix'] => 'zzTest précision ignorée',
			],
		]), 'les réponses partent');

		$this->actAs($this->eUserAdmin);

		$this->assertTrue($this->getLine($eDateEnrollment['id'])['surveyAnswered'], 'la ligne a répondu');
		$this->assertEquals([], DateEnrollmentLib::getSurveyOpenByUser($eDateEnrollment['user'])->getIds(), 'Mes formations ne le rappelle plus');

		$cSurveyResponse = $this->getResponses($eDate);
		$this->assertEquals(1, $cSurveyResponse->count(), 'une réponse sur la date');

		$this->assertEquals(
			[
				$questions['échelle'] => ['4', NULL],
				$questions['choix'] => ['Site', NULL],
				$questions['multiple'] => ['Banque'.SurveyAnswer::SEPARATOR.'Clôture', NULL],
			],
			$this->getAnswers($cSurveyResponse->first()),
			'l\'échelle, le libellé copié, les choix dans leur ordre, rien pour la question facultative vide, et pas de précision hors « Autre »'
		);

		$this->actAs(new \user\User());

		$this->assertEquals([\FailAction::class, 'DateEnrollment::surveyAnswered'], $this->executePage($this->getUrl($eDateEnrollment).'/:doSurvey', [
			'survey' => [
				$questions['échelle'] => '1',
				$questions['choix'] => '0',
				$questions['multiple'] => ['0'],
			],
		]), 'une seconde réponse est refusée');

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->getUrl($eDateEnrollment), [], 'GET', data: $data), 'le lien rouvert répond');
		$this->assertEquals(0, $data->cSurveyQuestion->count(), 'sans reposer les questions');

		$this->actAs($this->eUserAdmin);

		$this->assertEquals(1, $this->getResponses($eDate)->count(), 'toujours une réponse');

	}

	/**
	 * « Autre » demande sa précision et la range à part ; une note hors de l'échelle, un choix forgé,
	 * une question obligatoire laissée vide sont refusés sur leur champ, et rien ne s'écrit.
	 */
	public function testRefusals(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment, $questions] = $this->prepareSurveySent();

		$this->actAs(new \user\User());

		$answers = [
			$questions['échelle'] => '4',
			$questions['choix'] => '0',
			$questions['multiple'] => ['0'],
		];

		$cases = [
			'une note hors de l\'échelle' => [[$questions['échelle'] => '6'] + $answers, [], 'SurveyAnswer::value.scale', 'value['.$questions['échelle'].']'],
			'un choix forgé' => [[$questions['choix'] => '9'] + $answers, [], 'SurveyAnswer::value.choice', 'value['.$questions['choix'].']'],
			'un choix multiple forgé' => [[$questions['multiple'] => ['0', '7']] + $answers, [], 'SurveyAnswer::value.choice', 'value['.$questions['multiple'].']'],
			'« Autre » sans précision' => [[$questions['choix'] => SurveyAnswer::OTHER] + $answers, [], 'SurveyAnswer::other.other', 'other['.$questions['choix'].']'],
			'« Autre » précisé par une espace insécable' => [[$questions['choix'] => SurveyAnswer::OTHER] + $answers, [$questions['choix'] => "\u{00A0}"], 'SurveyAnswer::other.other', 'other['.$questions['choix'].']'],
			'une question obligatoire vide' => [array_diff_key($answers, [$questions['échelle'] => TRUE]), [], 'SurveyAnswer::value.required', 'value['.$questions['échelle'].']'],
		];

		foreach($cases as $case => [$survey, $other, $fail, $wrapper]) {

			$this->assertEquals([\FailAction::class, $fail], $this->executePage($this->getUrl($eDateEnrollment).'/:doSurvey', ['survey' => $survey, 'surveyOther' => $other], wrappers: $wrappers), $case.' est refusé');
			$this->assertEquals($wrapper, $wrappers[$fail], $case.' : le refus va sur son champ');

		}

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->getUrl($eDateEnrollment).'/:doSurvey', [
			'survey' => [$questions['choix'] => SurveyAnswer::OTHER] + $answers,
			'surveyOther' => [$questions['choix'] => 'zzTest une affiche'],
		]), '« Autre » précisé part');

		$this->actAs($this->eUserAdmin);

		$cSurveyResponse = $this->getResponses($eDate);

		$this->assertEquals(1, $cSurveyResponse->count(), 'seul l\'envoi accepté écrit une réponse');
		$this->assertEquals([SurveyAnswer::OTHER, 'zzTest une affiche'], $this->getAnswers($cSurveyResponse->first())[$questions['choix']], '« Autre » et sa précision');

	}

	/**
	 * Le questionnaire ferme `Date::SURVEY_DAYS` jours après l'envoi : le lien le dit, l'envoi est
	 * refusé. Une ligne qui ne l'a pas reçu n'a pas de questionnaire, ni un jeton inconnu.
	 */
	public function testClosedAndNotMailed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment, $questions] = $this->prepareSurveySent();

		// Le jeton posé sans `build()`, qui n'en construit pas : une ligne ajoutée après l'envoi en reçoit
		// un par la page publique ou par un autre e-mail, ce que le cas n'éprouve pas.
		$eDateEnrollmentLate = $this->enrollConfirmed($this->getDate($eDate), $this->createPerson());
		$eDateEnrollmentLate['token'] = bin2hex(random_bytes(15));
		DateEnrollmentLib::update($eDateEnrollmentLate, ['token']);

		$this->actAs(new \user\User());

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->getUrl($eDateEnrollmentLate), [], 'GET', data: $data), 'une ligne ajoutée après l\'envoi');
		$this->assertFalse(isset($data->eDateEnrollment), 'n\'a pas de questionnaire : la page introuvable');

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->getPath().'/inscription/'.str_repeat('a', 30).'/questionnaire', [], 'GET', data: $data), 'un jeton inconnu');
		$this->assertFalse(isset($data->eDateEnrollment), 'mène à la page introuvable');

		$this->setClock(date('Y-m-d H:i:s', strtotime($this->getDate($eDate)->getSurveyClosedAt().' + 1 SECOND')));

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->getUrl($eDateEnrollment), [], 'GET', data: $data), 'après la fermeture, le lien répond');
		$this->assertFalse($data->eDateEnrollment->acceptAnswerSurvey(), 'sans questionnaire ouvert');

		$this->assertEquals([\FailAction::class, 'DateEnrollment::surveyClosed'], $this->executePage($this->getUrl($eDateEnrollment).'/:doSurvey', [
			'survey' => [
				$questions['échelle'] => '4',
				$questions['choix'] => '0',
				$questions['multiple'] => ['0'],
			],
		]), 'et l\'envoi est refusé');

		$this->actAs($this->eUserAdmin);

		$this->assertEquals(0, $this->getResponses($eDate)->count(), 'aucune réponse');

	}

	/**
	 * Une page sans questionnaire à remplir garde une suite : clos ou déjà répondu, elle mène aux
	 * formations du réseau. Ouvert, le formulaire est le seul geste.
	 */
	public function testNoSurveyLeadsToCourses(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment, $questions] = $this->prepareSurveySent();

		$closedAt = strtotime($this->getDate($eDate)->getSurveyClosedAt());
		$courses = \structure\CommunityLib::getByStructure($this->eStructureNetwork)['fqn'].'/formations';

		$this->actAs(new \user\User());

		$this->assertEquals([1, []], $this->readSurvey($eDateEnrollment), 'ouvert, le formulaire et aucun lien');

		$this->setClock(date('Y-m-d H:i:s', $closedAt + 1));

		$this->assertEquals([0, [$courses]], $this->readSurvey($eDateEnrollment), 'clos, les formations du réseau');

		$this->setClock(date('Y-m-d H:i:s', $closedAt - 86400));

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->getUrl($eDateEnrollment).'/:doSurvey', [
			'survey' => [
				$questions['échelle'] => '4',
				$questions['choix'] => '0',
				$questions['multiple'] => ['0'],
			],
		]), 'la veille, les réponses partent');

		$this->assertEquals([0, [$courses]], $this->readSurvey($eDateEnrollment), 'déjà répondu, les formations du réseau aussi');

	}

	/**
	 * La porte se relit sous verrou dans la transaction : deux envois préparés sur la même ligne, la
	 * page ayant vu chaque fois un questionnaire ouvert, n'écrivent qu'une réponse. Elle ne porte que
	 * sa date, ses réponses que leur question : rien ne la rattache à la ligne ni à l'heure.
	 */
	public function testOnceAndAnonymous(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment, $questions] = $this->prepareSurveySent();

		$eDateEnrollment = $this->getLine($eDateEnrollment['id']);
		$this->assertTrue($eDateEnrollment->acceptAnswerSurvey(), 'la page voit le questionnaire ouvert');

		$cSurveyQuestion = SurveyQuestionLib::getByDate($eDate);
		$input = ['survey' => [$questions['échelle'] => '5', $questions['choix'] => '0', $questions['multiple'] => ['1']]];

		$fw = new \FailWatch();

		foreach([1, 2] as $send) {
			SurveyResponseLib::create(new SurveyResponse([
				'eDateEnrollment' => $eDateEnrollment,
				'cSurveyAnswer' => SurveyAnswerLib::buildByQuestions($cSurveyQuestion, $input),
			]));
		}

		$this->assertEquals(['DateEnrollment::surveyAnswered'], array_column($fw->get(), 1), 'le second envoi est refusé sous verrou');
		$this->assertEquals(1, $this->getResponses($eDate)->count(), 'une seule réponse');

		$this->assertEquals(['id', 'date'], SurveyResponse::model()->getProperties(), 'la réponse ne porte que sa date');
		$this->assertEquals(['id', 'response', 'question', 'value', 'other'], SurveyAnswer::model()->getProperties(), 'ses réponses que leur question');

	}

	/**
	 * La fiche d'une inscription nomme qui a répondu à la clôture du questionnaire, jamais avant, et ne dit rien d'une
	 * personne qui ne l'a pas reçu.
	 */
	public function testRecord(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment, $questions] = $this->prepareSurveySent();

		SurveyResponseLib::create(new SurveyResponse([
			'eDateEnrollment' => $eDateEnrollment,
			'cSurveyAnswer' => SurveyAnswerLib::buildByQuestions(SurveyQuestionLib::getByDate($eDate), ['survey' => [$questions['échelle'] => '5', $questions['choix'] => '0', $questions['multiple'] => ['1']]]),
		]));

		$getSurvey = fn(DateEnrollment $eDateEnrollment): ?array => $this->readRecord($eDateEnrollment)['Questionnaire de satisfaction'] ?? NULL;

		$this->actAs($this->eUserAdmin);
		$this->assertTrue($this->getLine($eDateEnrollment['id'])['surveyAnswered'], 'décor : la réponse est enregistrée');
		$this->assertEquals(NULL, $getSurvey($eDateEnrollment), 'avant la clôture, la fiche ne dit pas qui a répondu');

		$this->setClock($eDate->getSurveyClosedAt());

		$this->assertEquals(['A répondu', []], $getSurvey($eDateEnrollment), 'à la clôture, elle le dit');

		// Hors de `build()` : la réponse retirée, puis l'envoi, deux états que leur geste pose et que le cas ne rejoue pas.
		DateEnrollment::model()->update($eDateEnrollment, ['surveyAnswered' => FALSE]);
		$this->assertEquals(['N\'a pas répondu', []], $getSurvey($eDateEnrollment), 'ou qu\'elle n\'a pas répondu');

		DateEnrollment::model()->update($eDateEnrollment, ['surveyMailedAt' => NULL]);
		$this->assertEquals(NULL, $getSurvey($eDateEnrollment), 'sans questionnaire reçu, aucune rangée');

	}

	/**
	 * Les champs de réponse ne vont pas au journal des erreurs une fois la page chargée : l'adresse
	 * qu'il garde porte le jeton de la ligne. Les autres champs de la page restent en clair.
	 */
	public function testAnswersHiddenFromErrorLog(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eDateEnrollment] = $this->prepareSurveySent();

		$this->actAs(new \user\User());

		// La page a pu tourner avant dans le processus, ici ou dans un autre fichier du paquet : sa déclaration vaut
		// pour chaque exécution, et le cas la juge sur la page qu'il joue, pas sur ce qu'en a laissé une autre
		\dev\ErrorPhpLib::resetHiddenParameters();

		try {

			$this->executePage($this->getUrl($eDateEnrollment), [], 'GET');

			$this->assertEquals(\dev\ErrorPhpLib::HIDDEN_VALUE, \dev\ErrorPhpLib::hideSecret('post', 'survey', ['12' => '4']), 'les réponses sont cachées');
			$this->assertEquals(\dev\ErrorPhpLib::HIDDEN_VALUE, \dev\ErrorPhpLib::hideSecret('post', 'surveyOther', ['12' => 'zzTest']), 'leurs précisions aussi');
			$this->assertEquals('1', \dev\ErrorPhpLib::hideSecret('post', 'embed', '1'), 'un autre champ reste en clair');

		} finally {
			\dev\ErrorPhpLib::resetHiddenParameters();
			$this->actAs($this->eUserAdmin);
		}

	}

	/**
	 * Mes formations rappelle un questionnaire reçu et ouvert, avec le réseau de son adresse, jusqu'à
	 * sa fermeture. Après la réponse, `testAnswer()`.
	 */
	public function testMineReminder(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment] = $this->prepareSurveySent();

		$cDateEnrollment = DateEnrollmentLib::getSurveyOpenByUser($eDateEnrollment['user']);

		$this->assertEquals([$eDateEnrollment['id']], $cDateEnrollment->getIds(), 'le questionnaire reçu est rappelé');
		$this->assertTrue($cDateEnrollment->first()['eCommunity']->notEmpty(), 'avec le réseau de son adresse');

		$this->setClock(substr($this->getDate($eDate)->getSurveyClosedAt(), 0, 10).' 23:59:00');
		$this->assertEquals([$eDateEnrollment['id']], DateEnrollmentLib::getSurveyOpenByUser($eDateEnrollment['user'])->getIds(), 'encore le dernier soir');

		$this->setClock(date('Y-m-d H:i:s', strtotime($this->getDate($eDate)->getSurveyClosedAt().' + 1 SECOND')));
		$this->assertEquals([], DateEnrollmentLib::getSurveyOpenByUser($eDateEnrollment['user'])->getIds(), 'plus après la fermeture');

	}

	/**
	 * Une date du jour dont le questionnaire est parti à une personne confirmée, avec quatre questions :
	 * une échelle, un choix unique qui propose « Autre », des choix multiples, une réponse libre
	 * facultative. Rend la date, la ligne et l'identifiant de chaque question copiée.
	 *
	 * @return array{0: Date, 1: DateEnrollment, 2: array<string, int>}
	 */
	private function prepareSurveySent(): array {

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$this->postSurveyQuestion('zzTest satisfaction', EnrollmentQuestion::SCALE, extra: ['scaleLow' => 'Pas du tout', 'scaleHigh' => 'Tout à fait']);
		$this->postSurveyQuestion('zzTest moyen', EnrollmentQuestion::SINGLE, ['Bouche-à-oreille', 'Site'], ['other' => '1']);
		$this->postSurveyQuestion('zzTest sujets', EnrollmentQuestion::MULTIPLE, ['Banque', 'Caisse', 'Clôture']);
		$this->postSurveyQuestion('zzTest remarque', extra: ['required' => '0']);

		$eDate = $this->createDate($eCourse, 0);
		$eDateEnrollment = $this->enrollConfirmed($eDate, $this->createPerson());

		DateLib::sendSurvey($this->prepareDate($eDate));

		$eDate = $this->getDate($eDate);

		$questions = array_combine(
			['échelle', 'choix', 'multiple', 'libre'],
			SurveyQuestionLib::getByDate($eDate)->getIds()
		);

		return [$eDate, $this->getLine($eDateEnrollment['id']), $questions];

	}

	private function getDate(Date $eDate): Date {
		return DateLib::getById($eDate['id'], Date::getSelection());
	}

	private function getResponses(Date $eDate): \Collection {

		return SurveyResponse::model()
			->select(SurveyResponse::getSelection())
			->whereDate($eDate)
			->getCollection();

	}

	/**
	 * @return array<int, array{0: string, 1: ?string}> par question
	 */
	private function getAnswers(SurveyResponse $eSurveyResponse): array {

		$cSurveyAnswer = SurveyAnswer::model()
			->select(['question', 'value', 'other'])
			->whereResponse($eSurveyResponse)
			->getCollection();

		$answers = [];

		foreach($cSurveyAnswer as $eSurveyAnswer) {
			$answers[$eSurveyAnswer['question']['id']] = [$eSurveyAnswer['value'], $eSurveyAnswer['other']];
		}

		return $answers;

	}

	/**
	 * Le bloc du questionnaire tel que la page le rend.
	 *
	 * @return array{0: int, 1: string[]} ses formulaires, et chacun de ses liens par la fin de son adresse, dont le début
	 *   change avec le domaine qui sert les réseaux
	 */
	private function readSurvey(DateEnrollment $eDateEnrollment): array {

		// libxml ne connaît pas les balises SVG des icônes et le dirait en avertissement.
		$document = new \DOMDocument();
		$errors = libxml_use_internal_errors(TRUE);
		$document->loadHTML($this->renderRoute($this->getUrl($eDateEnrollment)));
		libxml_clear_errors();
		libxml_use_internal_errors($errors);

		$xpath = new \DOMXPath($document);
		$links = [];

		foreach($xpath->query('//*[@id="learning-public-survey"]//a') as $node) {
			$links[] = implode('/', array_slice(explode('/', $node->getAttribute('href')), -2));
		}

		return [$xpath->query('//*[@id="learning-public-survey"]//form')->length, $links];

	}

	private function getUrl(DateEnrollment $eDateEnrollment): string {
		return $this->getPath().'/inscription/'.$eDateEnrollment['token'].'/questionnaire';
	}

	private function getPath(): string {
		return 'reseau/'.\structure\CommunityLib::getByStructure($this->eStructureNetwork)['fqn'];
	}

}
?>
