<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * Le niveau de départ d'un stagiaire, objectif par objectif (G195, lot 2) : la grille demandée à un
 * membre une fois inscrit, le rattrapage par la fiche pour un membre et par la page de l'inscription
 * pour une ligne à jeton, jusqu'au début de la date, la formation sans objectifs, la liste des inscrits
 * et l'export, le libellé copié, et l'objectif répondu qui ne se retire pas de la liste par l'écran. Le
 * même refus par l'API est éprouvé dans `Api.t.php` (`testObjectiveListAnswered()`), et l'écran qui
 * suit l'envoi de la page publique dans `EnrollmentLevelAsked.t.php`.
 *
 * Le réseau est G3, dont le compte `USER_ADMIN` est conseiller le temps du test, et les personnes sont
 * des comptes fictifs en `example.org`. Tout s'écrit dans la transaction du test.
 *
 * Lancement : dev/test package=learning file=ObjectiveAnswer
 */
class ObjectiveAnswerTest extends LearningDateFixtureTest {

	const LABELS = ['zzTest Régler une bineuse', 'zzTest Choisir un outil', 'zzTest Placer les passages'];

	/**
	 * Le membre s'inscrit, puis le panneau lui demande son niveau : un niveau envoyé avec l'inscription ne
	 * s'écrit pas, un cran hors de l'échelle est refusé, un objectif laissé vide n'a pas de ligne, un index
	 * forgé est ignoré et le libellé est copié.
	 */
	public function testMemberEnrollment(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $objectives] = $this->seedDate();

		$eUser = $this->createMember();

		$this->assertEquals([\ViewAction::class, NULL], $this->enroll($eUser, $eDate, [$objectives[0] => '2']), 'l\'inscription passe, et le panneau demande le niveau');

		$eDateEnrollment = DateEnrollmentLib::getByDateAndUser($eDate, $eUser);

		$this->assertTrue($eDateEnrollment->notEmpty(), 'la ligne est écrite');
		$this->assertEquals([], $this->getLevels($eDateEnrollment), 'sans le niveau envoyé avec elle');

		$this->assertEquals([\FailAction::class, 'ObjectiveAnswer::rating.check'], $this->giveLevel($eUser, $eDateEnrollment, [$objectives[0] => '5', $objectives[1] => '2']), 'un cran hors de l\'échelle est refusé');
		$this->assertEquals([], $this->getLevels($eDateEnrollment), 'et rien ne s\'écrit');

		$this->assertEquals([\ReloadAction::class, NULL], $this->giveLevel($eUser, $eDateEnrollment, [$objectives[0] => '2', $objectives[2] => '4', 999999999 => '1']), 'le niveau passe');

		$this->assertEquals([$objectives[0] => 2, $objectives[2] => 4], $this->getLevels($eDateEnrollment), 'deux niveaux, l\'objectif laissé vide et l\'index forgé sans ligne');
		$this->assertEquals(self::LABELS[0], ObjectiveAnswerLib::getBeforeByDateEnrollment($eDateEnrollment)[$objectives[0]]['label'], 'le libellé de l\'objectif est copié');

	}

	/**
	 * L'envoi du membre rend la grille à la place du formulaire, dans la même couche d'historique : fermer le
	 * panneau revient à la page d'où il s'est ouvert et la recharge. Une couche de plus ferait recharger
	 * l'adresse du formulaire, qui refuse une personne déjà inscrite.
	 */
	public function testMemberPanel(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate] = $this->seedDate();

		$eUser = $this->createMember();

		$this->assertEquals([\ViewAction::class, NULL], $this->enroll($eUser, $eDate, data: $data), 'décor : l\'inscription passe');

		$this->actAs($eUser);

		$instructions = json_decode($this->renderAction(new \ViewAction($data, 'learning/dateEnrollment:doCreate')), TRUE)['__instructions'];

		[$name, [$panel]] = $instructions[0][1][0];

		$this->assertEquals(['pushPanel', 'panel-learning-date-enrollment', FALSE], [$name, $panel['id'], $panel['layer']], 'la grille prend la place du formulaire, sans couche de plus');
		$this->assertTrue(str_contains($panel['body'], 'data-ajax-form="/learning/dateEnrollment:doLevel"'), 'elle envoie le niveau');
		$this->assertEquals(['qs', '#panel-learning-date-enrollment', [['setAttribute', ['data-close', 'reload']]]], $instructions[1], 'et la fermer recharge la page');

	}

	/**
	 * Sans compte, un niveau envoyé avec l'inscription ne s'écrit pas ; la page de l'inscription par son
	 * jeton l'écrit puis le remplace jusqu'au début de la date, refuse un envoi vide, puis ne l'écrit plus.
	 * Le jeton sur l'adresse d'un autre réseau ne mène à rien.
	 */
	public function testPublicAndToken(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $objectives] = $this->seedDate();

		$email = 'zztest.niveau-public@example.org';

		$this->actAs(new \user\User());

		$data = $this->executeView($this->getPath().'/formations/'.$eDate['id'].'/:doCreate', [
			'firstName' => 'Zztest',
			'lastName' => 'Niveau',
			'email' => $email,
			'structureName' => 'zzTest structure',
			'trainee' => DateEnrollment::FARMER,
			'commitment' => ['presence', 'cancel', 'conditions'],
			'rating' => [$objectives[1] => '3'],
		] + self::PERSONAL, 'POST');

		$this->assertTrue($data instanceof \stdClass, 'la page publique accepte l\'inscription : '.(is_string($data) ? $data : 'vue'));

		$eDateEnrollment = $this->getPublicLine($eDate, $email);

		$this->assertEquals([], $this->getLevels($eDateEnrollment), 'sans le niveau envoyé avec l\'inscription');

		$path = $this->getPath().'/inscription/'.$eDateEnrollment['token'].'/:doLevel';

		$this->assertEquals([\FailAction::class, 'DateEnrollment::levels.empty'], $this->executePage($path, ['rating' => []]), 'un envoi sans aucun cran est refusé');
		$this->assertEquals(\RedirectAction::class, $this->executePage($path, ['rating' => [$objectives[1] => '3', $objectives[2] => '2']])[0], 'le rattrapage passe');
		$this->assertEquals([$objectives[1] => 3, $objectives[2] => 2], $this->getLevels($eDateEnrollment), 'et écrit le niveau');
		$this->assertEquals(\RedirectAction::class, $this->executePage($path, ['rating' => [$objectives[0] => '1', $objectives[1] => '4']])[0], 'un second passe');
		$this->assertEquals([$objectives[0] => 1, $objectives[1] => 4], $this->getLevels($eDateEnrollment), 'et remplace le niveau donné');

		$eCommunityOther = \structure\CommunityLib::getByStructure($this->getCommunity(\structure\FixtureLib::G2));

		if($this->assertDecorPresent($eCommunityOther->notEmpty(), 'le réseau G2 du décor, à l\'adresse duquel le jeton ne mène à rien') === FALSE) {
			return;
		}

		$result = $this->executePage('reseau/'.$eCommunityOther['fqn'].'/inscription/'.$eDateEnrollment['token'].'/:doLevel', ['rating' => [$objectives[0] => '2']]);

		$this->assertTrue(in_array($result[0], [\ReloadAction::class, \RedirectAction::class], TRUE) === FALSE, 'sur l\'adresse d\'un autre réseau, le jeton n\'écrit rien ('.$result[0].')');
		$this->assertEquals([$objectives[0] => 1, $objectives[1] => 4], $this->getLevels($eDateEnrollment), 'le niveau reste');

		// Un jeton faux ne désigne aucune ligne
		$result = $this->executePage($this->getPath().'/inscription/'.str_repeat('z', strlen($eDateEnrollment['token'])).'/:doLevel', ['rating' => [$objectives[0] => '2']]);

		$this->assertTrue(in_array($result[0], [\ReloadAction::class, \RedirectAction::class], TRUE) === FALSE, 'un jeton faux n\'écrit rien ('.$result[0].')');
		$this->assertEquals([$objectives[0] => 1, $objectives[1] => 4], $this->getLevels($eDateEnrollment), 'le niveau reste après le jeton faux');

		// Le jeton d'une autre inscription n'atteint que la sienne, même quand l'envoi nomme la première
		$emailOther = 'zztest.niveau-public-autre@example.org';

		$this->executeView($this->getPath().'/formations/'.$eDate['id'].'/:doCreate', [
			'firstName' => 'Zztest',
			'lastName' => 'Autre',
			'email' => $emailOther,
			'structureName' => 'zzTest structure',
			'trainee' => DateEnrollment::FARMER,
			'commitment' => ['presence', 'cancel', 'conditions'],
		] + self::PERSONAL, 'POST');

		$eDateEnrollmentOther = $this->getPublicLine($eDate, $emailOther);

		if($this->assertDecorPresent($eDateEnrollmentOther->notEmpty(), 'une seconde ligne publique sur la date, dont le jeton sert à viser la première') === FALSE) {
			return;
		}

		$this->executePage($this->getPath().'/inscription/'.$eDateEnrollmentOther['token'].'/:doLevel', ['id' => (string)$eDateEnrollment['id'], 'token' => $eDateEnrollment['token'], 'rating' => [$objectives[0] => '2']]);

		$this->assertEquals([$objectives[0] => 1, $objectives[1] => 4], $this->getLevels($eDateEnrollment), 'le jeton d\'une autre inscription n\'écrit rien sur la première');
		$this->assertEquals([$objectives[0] => 2], $this->getLevels($eDateEnrollmentOther), 'il n\'écrit que sur la sienne');

		$this->actAs($this->eUserAdmin);

		$this->moveDate($eDate, 0, '11:00:00');

		$this->actAs(new \user\User());

		$result = $this->executePage($path, ['rating' => [$objectives[0] => '3']]);

		$this->actAs($this->eUserAdmin);

		$this->assertTrue(in_array($result[0], [\ReloadAction::class, \RedirectAction::class], TRUE) === FALSE, 'la date commencée, le rattrapage est refusé ('.$result[0].')');
		$this->assertEquals([$objectives[0] => 1, $objectives[1] => 4], $this->getLevels($eDateEnrollment), 'et rien ne change');

	}

	/**
	 * Une place ajoutée par l'équipe confirme sa venue et donne son niveau dans le même formulaire ;
	 * un niveau laissé vide n'empêche pas la confirmation.
	 */
	public function testCommit(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $objectives] = $this->seedDate();

		$eDateEnrollment = $this->enrollPublicConfirmed($eDate, 'zztest.niveau-venue@example.org');

		// La place ajoutée par l'équipe n'a pas encore pris ses engagements : écrit hors de `build()`,
		// le décor pose l'état que `createByCommunity()` laisse, qu'aucun formulaire de la personne
		// ne construit.
		$eDateEnrollment['committedAt'] = NULL;
		DateEnrollment::model()->select(['committedAt'])->update($eDateEnrollment);

		$this->actAs(new \user\User());

		$result = $this->executePage($this->getPath().'/inscription/'.$eDateEnrollment['token'].'/:doCommit', [
			'commitment' => ['presence', 'cancel', 'conditions'],
			'rating' => [$objectives[2] => '2'],
		]);

		$this->actAs($this->eUserAdmin);

		$this->assertEquals(\RedirectAction::class, $result[0], 'la venue confirmée : '.$result[1]);
		$this->assertTrue($this->getLine($eDateEnrollment['id'])['committedAt'] !== NULL, 'les engagements pris');
		$this->assertEquals([$objectives[2] => 2], $this->getLevels($eDateEnrollment), 'et le niveau avec eux');

	}

	/**
	 * Le membre rattrape son niveau depuis la fiche, par son panneau, jusqu'au début de la date ; un
	 * autre compte ne lit ni n'écrit la grille de cette ligne.
	 */
	public function testMemberCatchUp(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $objectives] = $this->seedDate();

		$eUser = $this->createMember();
		$eDateEnrollment = $this->enrollConfirmed($eDate, $eUser);

		$this->assertEquals([], $this->getLevels($eDateEnrollment), 'inscrit sans niveau');

		$this->actAs($eUser);

		$data = $this->executeView('learning/dateEnrollment:updateLevel', ['id' => (string)$eDateEnrollment['id']]);

		$this->assertTrue($data instanceof \stdClass, 'le panneau s\'ouvre au membre : '.(is_string($data) ? $data : 'vue'));
		$this->assertEquals([\FailAction::class, 'DateEnrollment::levels.empty'], $this->executePage('learning/dateEnrollment:doLevel', ['id' => (string)$eDateEnrollment['id']]), 'un envoi vide est refusé');
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/dateEnrollment:doLevel', ['id' => (string)$eDateEnrollment['id'], 'rating' => [$objectives[0] => '3']]), 'le rattrapage passe');

		$this->assertEquals([$objectives[0] => 3], $this->getLevels($eDateEnrollment), 'le niveau rattrapé');

		$eUserOther = $this->createMember();

		$this->actAs($eUserOther);

		$this->assertTrue(is_string($this->executeView('learning/dateEnrollment:updateLevel', ['id' => (string)$eDateEnrollment['id']])), 'un autre compte n\'ouvre pas le panneau');
		$this->assertTrue($this->executePage('learning/dateEnrollment:doLevel', ['id' => (string)$eDateEnrollment['id'], 'rating' => [$objectives[0] => '1']])[0] !== \ReloadAction::class, 'ni n\'écrit');

		$this->actAs($this->eUserAdmin);

		$this->assertTrue($this->executePage('learning/dateEnrollment:doLevel', ['id' => (string)$eDateEnrollment['id'], 'rating' => [$objectives[0] => '1']])[0] !== \ReloadAction::class, 'l\'équipe non plus');
		$this->assertEquals([$objectives[0] => 3], $this->getLevels($eDateEnrollment), 'le niveau reste celui du membre');

		$this->moveDate($eDate, 0, '11:00:00');

		$this->actAs($eUser);

		$result = $this->executePage('learning/dateEnrollment:doLevel', ['id' => (string)$eDateEnrollment['id'], 'rating' => [$objectives[0] => '4']]);

		$this->actAs($this->eUserAdmin);

		$this->assertTrue($result[0] !== \ReloadAction::class, 'la date commencée, le membre ne l\'écrit plus');
		$this->assertEquals([$objectives[0] => 3], $this->getLevels($eDateEnrollment), 'et rien ne change');

	}

	/**
	 * La ligne disparait entre l'ouverture du panneau et son envoi, une formation supprimée ou deux lignes
	 * réunies : le niveau est refusé par son message, rien ne s'écrit et la transaction se referme.
	 */
	public function testEnrollmentGone(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $objectives] = $this->seedDate();

		$eDateEnrollment = $this->getLine($this->enrollConfirmed($eDate, $this->createMember())['id']);
		DateEnrollmentLib::fillLevels($eDateEnrollment);

		$fw = new \FailWatch();

		$eDateEnrollment->build(['levels'], ['rating' => [$objectives[0] => '3']]);

		$this->assertEquals([[], 1], [$this->getFails($fw), $eDateEnrollment['cObjectiveAnswer']->count()], 'le niveau est accepté tant que la ligne existe');

		// Hors du Lib, que rien n'appelle seul sur une ligne : elle part avec sa formation ou avec sa jumelle.
		DateEnrollment::model()->delete($eDateEnrollment);

		$states = \ModuleModel::getTransactionStates();

		ObjectiveAnswerLib::updateBefore($eDateEnrollment, $eDateEnrollment['cObjectiveAnswer']);

		$this->assertEquals(['DateEnrollment::levels.closed'], array_column($this->getFails($fw), 0), 'le refus a son message');
		$this->assertEquals([0, $states], [ObjectiveAnswer::model()->whereDateEnrollment($eDateEnrollment)->count(), \ModuleModel::getTransactionStates()], 'aucun niveau écrit, la pile de transactions rendue');

	}

	/**
	 * Une formation qui inscrit le jour même prend une place sur une date commencée, jusqu'à sa fin :
	 * le niveau de départ ne se donne plus, un niveau posté ne s'écrit pas.
	 */
	public function testStartedDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $objectives] = $this->seedDate();

		$this->assertEquals([\ReloadAction::class, NULL], $this->postParameters([
			'id' => (string)$eDate['course']['id'],
			'externalOnly' => '0',
			'externalUrl' => '',
			'enrollmentEndDays' => '0',
		]), 'décor : l\'inscription jusqu\'au jour même');

		$this->moveDate($eDate, 0, '11:00:00');

		$eUser = $this->createMember();

		$this->assertEquals([\ReloadAction::class, NULL], $this->enroll($eUser, $eDate, [$objectives[0] => '2']), 'la date commencée prend encore la place');
		$this->assertEquals([], $this->getLevels(DateEnrollmentLib::getByDateAndUser($eDate, $eUser)), 'sans le niveau posté');

	}

	/**
	 * L'accusé et le rappel, d'une ligne publique comme d'un membre, mènent à la grille sous un bouton qui
	 * la nomme tant qu'elle attend un niveau ; donné, ou sans objectifs, le bouton reprend son libellé
	 * d'avant. Il mène une ligne publique à la page de son inscription, un membre au rang de sa date sur la
	 * fiche, que la fiche rendue doit porter. L'accusé d'un membre n'est pas le même e-mail selon que sa
	 * place est confirmée aussitôt ou que sa demande attend. Le bouton se lit dans l'e-mail, document remis
	 * à la personne, rendu par `getMails()` sans envoi.
	 */
	public function testMails(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCatalogCourse();
		$eDate = $this->createDate($eCourse, 10);

		$eDateEnrollment = $this->enrollPublicConfirmed($eDate, 'zztest.niveau-mail@example.org');

		$eUser = $this->createMember();
		$eDateEnrollmentMember = $this->enrollConfirmed($eDate, $eUser);

		$urlEnrollment = DatePublicUi::urlEnrollment(\structure\CommunityLib::getByStructure($this->eStructureNetwork), $eDateEnrollment['token']);
		$urlFiche = \Lime::getUrl().'/formation/'.$eCourse['id'].'#learning-date-'.$eDate['id'];

		$this->assertEquals(['created' => NULL, 'reminded' => NULL], $this->getLevelButtons($eDateEnrollment), 'sans objectifs, pas de bouton de niveau');
		$this->assertEquals(['created' => NULL, 'reminded' => NULL], $this->getLevelButtons($eDateEnrollmentMember), 'ni pour un membre');

		$this->assertEquals([\ReloadAction::class, NULL], $this->postObjectives($eCourse, array_map(fn(string $label) => [NULL, $label], self::LABELS)), 'décor : les objectifs posés');
		$objectives = ObjectiveLib::getByCourse($eCourse)->getIds();

		$this->assertEquals(['created' => $urlEnrollment, 'reminded' => $urlEnrollment], $this->getLevelButtons($eDateEnrollment), 'la grille en attente, les deux e-mails y mènent');
		$this->assertEquals(['created' => $urlFiche, 'reminded' => $urlFiche], $this->getLevelButtons($eDateEnrollmentMember), 'ceux d\'un membre au rang de sa date');

		$this->actAs($eUser);
		$this->assertEquals(1, substr_count($this->renderRoute('formation/'.$eCourse['id']), ' id="learning-date-'.$eDate['id'].'"'), 'un rang que sa fiche porte une fois');
		$this->actAs($this->eUserAdmin);

		$eUserRequested = $this->createMember();
		$this->assertEquals([\ViewAction::class, NULL], $this->enroll($eUserRequested, $eDate), 'décor : un second membre s\'inscrit');

		$eDateEnrollmentRequested = DateEnrollmentLib::getByDateAndUser($eDate, $eUserRequested);
		$this->assertEquals([DateEnrollment::CONFIRMED, DateEnrollment::REQUESTED], [$this->getLine($eDateEnrollmentMember['id'])['status'], $eDateEnrollmentRequested['status']], 'décor : une place confirmée, une demande qui attend');
		$this->assertEquals(['created' => $urlFiche, 'reminded' => $urlFiche], $this->getLevelButtons($eDateEnrollmentRequested), 'ceux d\'un membre dont la demande attend aussi');

		$this->actAs(new \user\User());
		$this->assertEquals(\RedirectAction::class, $this->executePage($this->getPath().'/inscription/'.$eDateEnrollment['token'].'/:doLevel', ['rating' => [$objectives[0] => '2']])[0], 'décor : le niveau donné');
		$this->actAs($this->eUserAdmin);

		$this->assertEquals(['created' => NULL, 'reminded' => NULL], $this->getLevelButtons($eDateEnrollment), 'le niveau donné, le bouton reprend son libellé');
		$this->assertEquals(['created' => $urlFiche, 'reminded' => $urlFiche], $this->getLevelButtons($eDateEnrollmentMember), 'celui du membre attend encore le sien');

		$this->assertEquals([\ReloadAction::class, NULL], $this->giveLevel($eUser, $eDateEnrollmentMember, [$objectives[0] => '2']), 'décor : le niveau du membre donné');
		$this->assertEquals(['created' => NULL, 'reminded' => NULL], $this->getLevelButtons($eDateEnrollmentMember), 'et le bouton reprend son libellé');

	}

	/**
	 * Une formation sans objectifs listés n'a pas de grille : un niveau posté ne s'écrit pas, et la
	 * ligne ne l'accepte pas ensuite.
	 */
	public function testWithoutObjectives(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCatalogCourse();
		$eDate = $this->createDate($eCourse, 10);

		$eUser = $this->createMember();

		$this->assertEquals([\ReloadAction::class, NULL], $this->enroll($eUser, $eDate, [123 => '2']), 'l\'inscription passe');

		$eDateEnrollment = DateEnrollmentLib::getByDateAndUser($eDate, $eUser);

		$this->assertEquals([], $this->getLevels($eDateEnrollment), 'aucun niveau écrit');

		$eDateEnrollment = $this->getLine($eDateEnrollment['id']);
		DateEnrollmentLib::fillLevels($eDateEnrollment);

		$this->assertFalse($eDateEnrollment->acceptLevel(), 'et la grille reste fermée');

	}

	/**
	 * La liste nomme qui a donné son niveau, et l'export rend le cran de chaque objectif, avec le
	 * libellé auquel la personne a répondu quand l'objectif a été retouché depuis.
	 */
	public function testListAndExport(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $objectives] = $this->seedDate();

		$eUserAnswered = $this->createMember();
		$eUserSilent = $this->createMember();

		$this->enroll($eUserAnswered, $eDate);
		$this->enroll($eUserSilent, $eDate);

		$this->assertEquals([\ReloadAction::class, NULL], $this->giveLevel($eUserAnswered, DateEnrollmentLib::getByDateAndUser($eDate, $eUserAnswered), [$objectives[0] => '1', $objectives[1] => '4']), 'décor : une personne sur deux donne son niveau');

		$this->postObjectives($eDate['course'], [
			[$objectives[0], 'zzTest Régler une bineuse à doigts'],
			[$objectives[1], self::LABELS[1]],
			[$objectives[2], self::LABELS[2]],
		]);

		$eDateExport = $this->prepareDate($eDate);
		$cDateEnrollment = DateEnrollmentLib::getByDate($eDate);

		DateEnrollmentLib::fillExport($eDateExport, $cDateEnrollment);

		$answered = [];

		foreach($cDateEnrollment as $eDateEnrollment) {
			$answered[$eDateEnrollment['user']['id']] = $eDateEnrollment['cObjectiveAnswerBefore']->notEmpty();
		}

		$this->assertEquals([$eUserAnswered['id'] => TRUE, $eUserSilent['id'] => FALSE], $answered, 'la liste nomme qui a répondu');

		$export = new DateEnrollmentUi()->getExport($eDateExport, $cDateEnrollment);

		$this->assertEquals(['Niveau de départ, zzTest Régler une bineuse à doigts', 'Niveau de départ, '.self::LABELS[1], 'Niveau de départ, '.self::LABELS[2]], array_slice($export[0], -3), 'une colonne par objectif, sous son libellé du jour');

		$cells = [];

		foreach(array_slice($export, 1) as $line) {
			$cells[$line[2]] = array_slice($line, -3);
		}

		$this->assertEquals([
			'Je ne connais pas, en réponse à « '.self::LABELS[0].' »',
			'Je pourrais l\'expliquer à quelqu\'un',
			'',
		], $cells[$eUserAnswered['email']], 'le cran de chaque objectif, et le libellé d\'alors sur l\'objectif retouché');
		$this->assertEquals(['', '', ''], $cells[$eUserSilent['email']], 'des cases vides sans niveau');

	}

	/**
	 * La fiche d'une inscription dit le niveau de chaque objectif, sous le libellé auquel la personne a répondu, et
	 * l'objectif laissé vide. Sans aucun niveau, une seule rangée le dit ; une ligne annulée n'en a pas, ni une formation
	 * sans objectif.
	 */
	public function testRecord(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $objectives] = $this->seedDate();

		$eUserAnswered = $this->createMember();
		$eUserSilent = $this->createMember();

		$this->enroll($eUserAnswered, $eDate);
		$this->enroll($eUserSilent, $eDate);

		$eDateEnrollmentAnswered = DateEnrollmentLib::getByDateAndUser($eDate, $eUserAnswered);
		$eDateEnrollmentSilent = DateEnrollmentLib::getByDateAndUser($eDate, $eUserSilent);

		$this->assertEquals([\ReloadAction::class, NULL], $this->giveLevel($eUserAnswered, $eDateEnrollmentAnswered, [$objectives[0] => '1', $objectives[2] => '4']), 'décor : une personne sur deux donne son niveau');

		$this->postObjectives($eDate['course'], [
			[$objectives[0], 'zzTest Régler une bineuse à doigts'],
			[$objectives[1], self::LABELS[1]],
			[$objectives[2], self::LABELS[2]],
		]);

		$labels = array_flip([...self::LABELS, 'zzTest Régler une bineuse à doigts', 'Niveau de départ']);

		$this->assertEquals([
			self::LABELS[0] => ['Je ne connais pas', []],
			self::LABELS[1] => ['Non renseigné', []],
			self::LABELS[2] => ['Je pourrais l\'expliquer à quelqu\'un', []],
		], array_intersect_key($this->readRecord($eDateEnrollmentAnswered), $labels), 'le cran de chaque objectif, sous le libellé d\'alors pour l\'objectif retouché');

		$this->assertEquals(['Niveau de départ' => ['Non renseigné', []]], array_intersect_key($this->readRecord($eDateEnrollmentSilent), $labels), 'une seule rangée sans niveau');

		DateEnrollmentLib::cancel($this->getLine($eDateEnrollmentSilent['id']), DateEnrollment::USER);

		$this->assertEquals([], array_intersect_key($this->readRecord($eDateEnrollmentSilent), $labels), 'annulée, son niveau ne s\'attend plus');

		[$eCourseWithout] = $this->seedCourse(quiz: FALSE, first: FALSE);
		$eDateEnrollmentWithout = $this->enrollConfirmed($this->createDate($eCourseWithout, 10), $this->createPerson());

		$this->assertEquals([], array_intersect_key($this->readRecord($eDateEnrollmentWithout), $labels), 'sans objectif, la fiche n\'en parle pas');

	}

	/**
	 * Un objectif répondu se retouche mais ne se retire pas de la liste par l'écran ; un objectif sans
	 * réponse se retire.
	 */
	public function testRemoveAnswered(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $objectives] = $this->seedDate();

		$eUser = $this->createMember();
		$this->enroll($eUser, $eDate);

		$this->assertEquals([\ReloadAction::class, NULL], $this->giveLevel($eUser, DateEnrollmentLib::getByDateAndUser($eDate, $eUser), [$objectives[0] => '2']), 'décor : une réponse au premier objectif');

		$this->assertEquals([\FailAction::class, 'Course::objectiveList.answered'], $this->postObjectives($eDate['course'], [
			[$objectives[1], self::LABELS[1]],
			[$objectives[2], self::LABELS[2]],
		]), 'l\'objectif répondu ne se retire pas');

		$this->assertEquals($objectives, ObjectiveLib::getByCourse($eDate['course'])->getIds(), 'la liste reste entière');

		$this->assertEquals([\ReloadAction::class, NULL], $this->postObjectives($eDate['course'], [
			[$objectives[0], 'zzTest Régler une bineuse retouchée'],
			[$objectives[1], self::LABELS[1]],
		]), 'il se retouche, et un objectif sans réponse se retire');

		$cObjective = ObjectiveLib::getByCourse($eDate['course']);

		$this->assertEquals([$objectives[0], $objectives[1]], $cObjective->getIds(), 'l\'objectif sans réponse est retiré');
		$this->assertEquals('zzTest Régler une bineuse retouchée', $cObjective[$objectives[0]]['label'], 'l\'objectif répondu est retouché');

		ObjectiveAnswerLib::fillAnswers($cObjective);

		$this->assertEquals([1, 0], $cObjective->getColumn('answers'), 'le panneau compte qui a répondu');

	}

	/**
	 * Une date à dix jours d'une formation du réseau ouverte aux fermes, et ses trois objectifs,
	 * posés par le panneau de la fiche technique.
	 *
	 * @return array{0: Date, 1: int[]}
	 */
	private function seedDate(): array {

		$eCourse = $this->seedCatalogCourse();

		$eDate = $this->createDate($eCourse, 10);

		$result = $this->postObjectives($eCourse, array_map(fn(string $label) => [NULL, $label], self::LABELS));

		$this->assertEquals([\ReloadAction::class, NULL], $result, 'décor : les objectifs posés');

		return [DateLib::getById($eDate['id']), ObjectiveLib::getByCourse($eCourse)->getIds()];

	}

	/**
	 * Une formation du réseau ouverte aux fermes, au catalogue public, où le membre et la page
	 * publique prennent une place.
	 */
	private function seedCatalogCourse(): Course {

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$eCourse['catalog'] = Course::ACCEPTED;
		CourseLib::updateCatalog($eCourse);

		return $eCourse;

	}

	/**
	 * La liste comme le panneau de la fiche technique la poste, une ligne par rang : `[id ou NULL, libellé]`.
	 */
	private function postObjectives(Course $eCourse, array $rows): array {

		$input = ['id' => (string)$eCourse['id'], 'objectiveList' => ['posted' => '1']];

		foreach($rows as $index => [$id, $label]) {
			$input['objectiveList']['id'][$index] = ($id === NULL) ? '' : (string)$id;
			$input['objectiveList']['label'][$index] = $label;
		}

		return $this->executePage('learning/course:doUpdateDetails', $input);

	}

	/**
	 * Pour l'accusé et le rappel, l'adresse du bouton « Indiquer mon niveau de départ » dans le HTML de
	 * l'e-mail, NULL quand il porte un autre libellé.
	 */
	private function getLevelButtons(DateEnrollment $eDateEnrollment): array {

		$buttons = [];

		foreach(['created', 'reminded'] as $event) {
			$mails = DateEnrollmentLib::getMails($this->getLine($eDateEnrollment['id']), $event);
			preg_match('/<a [^>]*href="([^"]+)"[^>]*>\s*'.preg_quote(s("Indiquer mon niveau de départ"), '/').'/u', $mails[0]['content'][2], $matches);
			$buttons[$event] = $matches[1] ?? NULL;
		}

		return $buttons;

	}

	private function getLevels(DateEnrollment $eDateEnrollment): array {
		return ObjectiveAnswerLib::getBeforeByDateEnrollment($eDateEnrollment)->makeArray(fn(ObjectiveAnswer $e) => $e['rating'], preserveKeys: TRUE);
	}

	private function getPath(): string {
		return 'reseau/'.\structure\CommunityLib::getByStructure($this->eStructureNetwork)['fqn'];
	}

	private function getPublicLine(Date $eDate, string $email): DateEnrollment {

		return DateEnrollment::model()
			->select(DateEnrollment::getSelection())
			->whereDate($eDate)
			->whereEmail($email)
			->get();

	}

	/**
	 * Un compte fictif membre de la ferme rattachée au réseau.
	 */
	private function createMember(): \user\User {

		$eUser = $this->createPerson();
		$this->join($eUser, $this->eStructureFarm);

		return $eUser;

	}

	/**
	 * L'inscription par le panneau du membre, avec un niveau que le formulaire ne propose pas (`$levels`).
	 */
	private function enroll(\user\User $eUser, Date $eDate, array $levels = [], ?\stdClass &$data = NULL): array {

		$this->actAs($eUser);

		$result = $this->executePage('learning/dateEnrollment:doCreate', [
			'date' => (string)$eDate['id'],
			'commitment' => ['presence', 'cancel', 'conditions'],
			'structure' => '',
			'trainee' => DateEnrollment::FARMER,
			'rating' => $levels,
		] + self::PERSONAL, data: $data);

		$this->actAs($this->eUserAdmin);

		return $result;

	}

	/**
	 * Le niveau par le panneau du membre, une fois inscrit ou depuis la fiche, dans `rating[<objectif>]`.
	 */
	private function giveLevel(\user\User $eUser, DateEnrollment $eDateEnrollment, array $levels): array {

		$this->actAs($eUser);

		$result = $this->executePage('learning/dateEnrollment:doLevel', ['id' => (string)$eDateEnrollment['id'], 'rating' => $levels]);

		$this->actAs($this->eUserAdmin);

		return $result;

	}

}
?>
