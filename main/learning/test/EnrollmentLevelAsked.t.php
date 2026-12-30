<?php
namespace learning;

require_once __DIR__.'/LearningReviewFixture.t.php';

/**
 * Le niveau de départ demandé par l'écran qui suit l'inscription de la page publique. Il ne s'écrit que
 * sur la ligne que ce navigateur vient d'écrire, sur la date de l'adresse, quand la ligne et le
 * navigateur ont le même compte ou n'en ont aucun ; sinon rien ne s'écrit, et la réponse est la même, ce
 * qui laisse ignorer si l'adresse tapée était déjà inscrite. Chaque refus se joue avec et sans ligne.
 *
 * La grille elle-même, celle du panneau du membre et de la page de l'inscription, est dans
 * `ObjectiveAnswer.t.php`, et le retour du paiement dans `payment/test/DateEnrollmentPayment.t.php`.
 *
 * Lancement : dev/test package=learning file=EnrollmentLevelAsked
 */
class EnrollmentLevelAskedTest extends LearningReviewFixtureTest {

	const LABELS = ['zzTest Régler une bineuse', 'zzTest Choisir un outil'];

	public function setUp(): void {

		parent::setUp();

		DateEnrollmentLib::forgetWritten();

	}

	/** La session vit dans le processus : une ligne gardée ici arriverait au test suivant, qu'aucune annulation ne vide. */
	public function tearDown(): void {

		DateEnrollmentLib::forgetWritten();

		parent::tearDown();

	}

	/**
	 * Personne de connecté, une ligne sans compte : le niveau s'écrit, une fois.
	 */
	public function testVisitor(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $objectives] = $this->seedLevelDate();

		$this->actAs(new \user\User());

		$this->assertEquals([\ViewAction::class, NULL], $this->enroll($eDate, 'zztest.niveau-visiteur@example.org'), 'le visiteur s\'inscrit');

		$eDateEnrollment = $this->getLineByEmail($eDate, 'zztest.niveau-visiteur@example.org');

		$this->assertEquals([], $this->getLevels($eDateEnrollment), 'sans niveau, que l\'écran suivant demande');
		$this->assertEquals([\ViewAction::class, NULL], $this->answer($eDate, [$objectives[0] => '2']), 'il le donne');
		$this->assertEquals([$objectives[0] => 2], $this->getLevels($eDateEnrollment), 'le niveau est sur sa ligne');

		$this->assertEquals([\ViewAction::class, NULL], $this->answer($eDate, [$objectives[0] => '4', $objectives[1] => '4']), 'un second envoi reçoit la même réponse');
		$this->assertEquals([$objectives[0] => 2], $this->getLevels($eDateEnrollment), 'et n\'écrit plus');

	}

	/**
	 * Un compte qui s'inscrit par la page publique : sa ligne est ouverte quand il donne son niveau.
	 */
	public function testAccount(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $objectives] = $this->seedLevelDate();

		$eUser = $this->createPerson();
		$this->actAs($eUser);

		$this->assertEquals([\ViewAction::class, NULL], $this->enroll($eDate, $eUser['email']), 'le compte s\'inscrit');

		$eDateEnrollment = DateEnrollmentLib::getByDateAndUser($eDate, $eUser);

		$this->assertEquals([\ViewAction::class, NULL], $this->answer($eDate, [$objectives[1] => '3']), 'il donne son niveau');
		$this->assertEquals([$objectives[1] => 3], $this->getLevels($eDateEnrollment), 'le niveau est sur sa ligne');

		$this->assertEquals([\ViewAction::class, NULL], $this->answer($eDate, [$objectives[1] => '1']), 'un second envoi reçoit la même réponse');
		$this->assertEquals([$objectives[1] => 3], $this->getLevels($eDateEnrollment), 'et n\'écrit plus');

	}

	/**
	 * Un navigateur qui n'a rien écrit : ni l'identifiant ni le jeton d'une ligne envoyés avec le niveau, ni
	 * la ligne du compte connecté sur la date n'en désignent une.
	 */
	public function testNothingWritten(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $objectives] = $this->seedLevelDate();

		$eUser = $this->createPerson();
		$eDateEnrollmentAccount = $this->enrollConfirmed($eDate, $eUser);
		$eDateEnrollment = $this->enrollPublicConfirmed($eDate, 'zztest.niveau-ailleurs@example.org');

		// Une ligne écrite par un autre navigateur : le décor passe par le Lib, que la session ne voit pas.
		foreach(['un visiteur' => new \user\User(), 'le compte de la ligne' => $eUser] as $case => $eUserOnline) {

			$this->actAs($eUserOnline);

			foreach([$eDateEnrollment, $eDateEnrollmentAccount] as $eDateEnrollmentTarget) {

				$this->assertEquals(
					[\ViewAction::class, NULL],
					$this->answer($eDate, [$objectives[0] => '2'], ['id' => (string)$eDateEnrollmentTarget['id'], 'token' => (string)$eDateEnrollmentTarget['token'], 'email' => 'zztest.niveau-ailleurs@example.org']),
					$case.' reçoit la réponse de tous'
				);

			}

		}

		$this->assertEquals([[], []], [$this->getLevels($eDateEnrollment), $this->getLevels($eDateEnrollmentAccount)], 'et rien ne s\'écrit sur aucune ligne');

	}

	/**
	 * Sur un ordinateur partagé, le niveau de la personne suivante ne part pas sur la ligne de la
	 * précédente, que son envoi soit refusé, tu, ou écrit.
	 */
	public function testNextPerson(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $objectives] = $this->seedLevelDate();

		$this->enrollPublicConfirmed($eDate, 'zztest.niveau-deja@example.org');

		$this->actAs(new \user\User());

		$this->assertEquals([\ViewAction::class, NULL], $this->enroll($eDate, 'zztest.niveau-avant@example.org'), 'décor : la première personne s\'inscrit');
		$eDateEnrollmentBefore = $this->getLineByEmail($eDate, 'zztest.niveau-avant@example.org');

		$this->assertEquals(\FailAction::class, $this->enroll($eDate, 'zztest.niveau-refus@example.org', ['firstName' => ''])[0], 'l\'envoi de la suivante est refusé');
		$this->answer($eDate, [$objectives[0] => '1']);
		$this->assertEquals([], $this->getLevels($eDateEnrollmentBefore), 'un envoi refusé oublie la ligne d\'avant');

		$this->assertEquals([\ViewAction::class, NULL], $this->enroll($eDate, 'zztest.niveau-encore@example.org'), 'décor : une autre personne s\'inscrit');
		$eDateEnrollmentAgain = $this->getLineByEmail($eDate, 'zztest.niveau-encore@example.org');

		$this->assertEquals([\ViewAction::class, NULL], $this->enroll($eDate, 'zztest.niveau-deja@example.org'), 'la suivante tape une adresse déjà inscrite');
		$this->assertEquals([\ViewAction::class, NULL], $this->answer($eDate, [$objectives[0] => '1']), 'son niveau reçoit la réponse de tous');
		$this->assertEquals([[], []], [$this->getLevels($eDateEnrollmentAgain), $this->getLevels($this->getLineByEmail($eDate, 'zztest.niveau-deja@example.org'))], 'sans rien écrire sur la ligne d\'avant ni sur celle de l\'adresse');

		$this->enroll($eDate, 'zztest.niveau-une@example.org');
		$this->enroll($eDate, 'zztest.niveau-deux@example.org');
		$this->answer($eDate, [$objectives[0] => '3']);

		$this->assertEquals([], $this->getLevels($this->getLineByEmail($eDate, 'zztest.niveau-une@example.org')), 'deux inscriptions de suite, rien sur la première');
		$this->assertEquals([$objectives[0] => 3], $this->getLevels($this->getLineByEmail($eDate, 'zztest.niveau-deux@example.org')), 'le niveau est sur la seconde');

	}

	/**
	 * La ligne d'une autre date vaut une absence, même date de la même formation, et l'adresse d'un autre
	 * réseau n'ouvre pas la date.
	 */
	public function testOtherDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $objectives] = $this->seedLevelDate();
		$eDateOther = $this->createDate($eDate['course'], 20);

		$eCommunityOther = \structure\CommunityLib::getByStructure($this->getCommunity(\structure\FixtureLib::G4));

		if($this->assertDecorPresent($eCommunityOther->notEmpty(), 'le réseau G4 du décor, à l\'adresse duquel la date ne s\'ouvre pas') === FALSE) {
			return;
		}

		$this->assertTrue($this->executeView('reseau/'.$eCommunityOther['fqn'].'/formations', []) instanceof \stdClass, 'décor : l\'autre réseau a ses formations à son adresse');

		foreach($this->getOnlineCases() as $case => $eUserOnline) {

			$email = 'zztest.niveau-date-'.$case.'@example.org';

			$this->actAs($this->eUserAdmin);

			// La personne a aussi sa ligne sur l'autre date, écrite par un autre navigateur
			$eDateEnrollmentOther = $eUserOnline->empty() ? $this->enrollPublicConfirmed($eDateOther, $email) : $this->enrollConfirmed($eDateOther, $eUserOnline);

			$this->actAs($eUserOnline);
			$this->assertEquals([\ViewAction::class, NULL], $this->enroll($eDate, $email), 'décor : '.$case.' inscrit');
			$eDateEnrollment = $this->getLine(\session\SessionLib::get(DateEnrollmentLib::SESSION_WRITTEN));

			$this->assertEquals([\ViewAction::class, NULL], $this->answer($eDateOther, [$objectives[0] => '2']), $case.', sur l\'autre date, la réponse de tous');
			$this->assertEquals([[], []], [$this->getLevels($eDateEnrollment), $this->getLevels($eDateEnrollmentOther)], 'et rien ne s\'écrit sur aucune des deux');

			$this->assertEquals([\FailAction::class, 'learning\Course::unpublished'], $this->executePage('reseau/'.$eCommunityOther['fqn'].'/formations/'.$eDate['id'].'/:doLevel', ['rating' => [$objectives[0] => '2']]), $case.', à l\'adresse d\'un autre réseau, la date ne s\'ouvre pas');
			$this->assertEquals([], $this->getLevels($eDateEnrollment), 'et rien ne s\'écrit');

			$this->executePage($this->getPath().'/formations/'.$eDate['id'].'/:doLevel', ['rating' => [$objectives[0] => '2']], data: $data);
			$this->assertTrue($data->e['date']->is($eDate), $case.', à l\'adresse du sien, elle se charge');
			$this->assertEquals([$objectives[0] => 2], $this->getLevels($eDateEnrollment), 'et le niveau s\'écrit');

		}

	}

	/**
	 * La ligne et le navigateur ont le même compte, ou aucun des deux n'en a. Le refus est muet.
	 */
	public function testSameAccount(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $objectives] = $this->seedLevelDate();
		$rating = [$objectives[0] => '2'];

		$eUserOther = $this->createPerson();

		// Une ligne sans compte, une autre personne connectée depuis, puis plus personne
		$this->actAs(new \user\User());
		$this->enroll($eDate, 'zztest.niveau-sans-compte@example.org');
		$eDateEnrollment = $this->getLineByEmail($eDate, 'zztest.niveau-sans-compte@example.org');

		$this->actAs($eUserOther);
		$this->assertEquals([\ViewAction::class, NULL], $this->answer($eDate, $rating), 'un compte connecté depuis reçoit la réponse de tous');
		$this->assertEquals([], $this->getLevels($eDateEnrollment), 'sans écrire sur la ligne sans compte');

		$this->actAs(new \user\User());
		$this->answer($eDate, $rating);
		$this->assertEquals($this->toLevels($rating), $this->getLevels($eDateEnrollment), 'déconnecté, le visiteur retrouve sa ligne');

		// Une ligne sans compte, le titulaire de l'adresse connecté depuis : la connexion lui rattache la ligne
		$this->enroll($eDate, 'zztest.niveau-titulaire@example.org');
		$eDateEnrollmentHolder = $this->getLineByEmail($eDate, 'zztest.niveau-titulaire@example.org');

		$eUserHolder = $this->createUser('zztest.niveau-titulaire@example.org');
		UserObserverLib::logIn($eUserHolder);

		if($this->assertTrue($this->getLine($eDateEnrollmentHolder['id'])['user']->is($eUserHolder), 'décor : la connexion rattache la ligne') === FALSE) {
			return;
		}

		$this->actAs(new \user\User());
		$this->assertEquals([\ViewAction::class, NULL], $this->answer($eDate, $rating), 'après une déconnexion, la réponse de tous');
		$this->assertEquals([], $this->getLevels($eDateEnrollmentHolder), 'un visiteur n\'écrit pas sur la ligne d\'un compte');

		$this->actAs($eUserOther);
		$this->assertEquals([\ViewAction::class, NULL], $this->answer($eDate, $rating), 'un autre compte, la réponse de tous');
		$this->assertEquals([], $this->getLevels($eDateEnrollmentHolder), 'qui n\'écrit pas non plus');

		$this->actAs($eUserHolder);
		$this->answer($eDate, $rating);
		$this->assertEquals($this->toLevels($rating), $this->getLevels($eDateEnrollmentHolder), 'le titulaire écrit sur la sienne');

	}

	/**
	 * Chaque refus est le même avec et sans ligne à écrire, pour un visiteur comme pour un compte.
	 */
	public function testRefusals(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $objectives] = $this->seedLevelDate();
		$cases = $this->getOnlineCases();

		$lines = [];
		$keep = [];

		foreach($cases as $case => $eUserOnline) {

			$this->actAs($eUserOnline);
			$this->assertEquals([\ViewAction::class, NULL], $this->enroll($eDate, 'zztest.niveau-refus-'.$case.'@example.org'), 'décor : '.$case.' inscrit');

			$keep[$case] = \session\SessionLib::get(DateEnrollmentLib::SESSION_WRITTEN);
			$lines[$case] = $this->getLine($keep[$case]);

		}

		$assertSame = function(array $rating, string $fail, string $message) use($eDate, $cases, $keep): void {

			foreach($cases as $case => $eUserOnline) {

				$this->actAs($eUserOnline);

				DateEnrollmentLib::forgetWritten();
				$this->assertEquals([\FailAction::class, $fail], $this->answer($eDate, $rating), $message.', '.$case.' sans ligne');

				\session\SessionLib::set(DateEnrollmentLib::SESSION_WRITTEN, $keep[$case]);
				$this->assertEquals([\FailAction::class, $fail], $this->answer($eDate, $rating), $message.', '.$case.' avec sa ligne');

			}

		};

		$assertSame([], 'DateEnrollment::levels.empty', 'aucun cran');
		$assertSame([$objectives[0] => '5'], 'ObjectiveAnswer::rating.check', 'un cran hors de l\'échelle');

		$this->actAs($this->eUserAdmin);
		$this->moveDate($eDate, 0, '11:00:00');

		$assertSame([$objectives[0] => '2'], 'learning\DateEnrollment::levels.closed', 'la date commencée');

		$this->assertEquals([[], []], [$this->getLevels($lines['visiteur']), $this->getLevels($lines['compte'])], 'aucun refus n\'écrit');

	}

	/**
	 * La ligne annulée depuis l'envoi vaut une absence : la refuser dirait que l'adresse n'était pas inscrite.
	 */
	public function testCanceled(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $objectives] = $this->seedLevelDate();

		foreach($this->getOnlineCases() as $case => $eUserOnline) {

			$this->actAs($eUserOnline);
			$this->assertEquals([\ViewAction::class, NULL], $this->enroll($eDate, 'zztest.niveau-annulee-'.$case.'@example.org'), 'décor : '.$case.' inscrit');
			$eDateEnrollment = $this->getLine(\session\SessionLib::get(DateEnrollmentLib::SESSION_WRITTEN));

			$this->actAs($this->eUserAdmin);
			DateEnrollmentLib::cancel($eDateEnrollment, DateEnrollment::COMMUNITY);
			$this->assertEquals(DateEnrollment::CANCELED, $this->getLine($eDateEnrollment['id'])['status'], 'décor : l\'équipe annule la demande');

			$this->actAs($eUserOnline);
			$this->assertEquals([\ViewAction::class, NULL], $this->answer($eDate, [$objectives[0] => '2']), $case.', la réponse de tous');
			$this->assertEquals([], $this->getLevels($eDateEnrollment), 'et rien ne s\'écrit sur une ligne annulée');

		}

	}

	/**
	 * Une ligne annulée puis rouverte ne garde pas le niveau d'avant, qui se redemande.
	 */
	public function testReopened(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $objectives] = $this->seedLevelDate();
		$email = 'zztest.niveau-rouverte@example.org';

		$this->actAs(new \user\User());
		$this->enroll($eDate, $email);
		$this->answer($eDate, [$objectives[0] => '2']);

		$eDateEnrollment = $this->getLineByEmail($eDate, $email);
		$this->assertEquals([$objectives[0] => 2], $this->getLevels($eDateEnrollment), 'décor : le niveau donné');

		DateEnrollmentLib::cancel($this->getLine($eDateEnrollment['id']), DateEnrollment::USER);
		$this->enroll($eDate, $email);

		$this->assertTrue($this->getLine($eDateEnrollment['id'])->isOpen(), 'décor : la même ligne rouverte');
		$this->assertEquals([], $this->getLevels($eDateEnrollment), 'sans son niveau d\'avant');

		$this->answer($eDate, [$objectives[1] => '4']);
		$this->assertEquals([$objectives[1] => 4], $this->getLevels($eDateEnrollment), 'le niveau redemandé est sur la ligne');

	}

	/**
	 * L'écran d'après l'envoi est le même, mot pour mot, que l'adresse soit neuve ou déjà inscrite sur la
	 * date, sur la page comme dans l'intégration au site du réseau. Le HTML se lit ici parce que la
	 * promesse porte sur lui : tout écart dirait qui est inscrit. L'adresse d'un compte se compare à elle-même,
	 * la carte du compte (`DatePublicUi::getAccountCard()`) invitant la sienne à se connecter ; la question
	 * du niveau, elle, est la même pour les deux.
	 */
	public function testSameScreen(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		foreach([FALSE, TRUE] as $embed) {

			$case = $embed ? 'intégrée' : 'sur la page';

			[$eDate] = $this->seedLevelDate(first: $embed === FALSE);

			$levels = [];

			foreach([FALSE, TRUE] as $withAccount) {

				$email = 'zztest.niveau-ecran-'.(int)$embed.(int)$withAccount.'@example.org';
				$person = $case.($withAccount ? ', un compte' : ', sans compte');

				if($withAccount) {
					$eUser = $this->createUser($email);
				}

				$this->actAs(new \user\User());

				$new = $this->getSent($eDate, $email, $embed);
				$this->assertTrue(\session\SessionLib::exists(DateEnrollmentLib::SESSION_WRITTEN), $person.', décor : l\'adresse neuve laisse une ligne');

				// Un autre navigateur : celui qui a écrit la ligne lit la sienne (`DateEnrollmentLib::createPublic()`).
				DateEnrollmentLib::forgetWritten();

				$this->assertEquals($new, $this->getSent($eDate, $email, $embed), $person.', l\'adresse déjà inscrite reçoit le même écran');
				$this->assertFalse(\session\SessionLib::exists(DateEnrollmentLib::SESSION_WRITTEN), $person.', décor : elle n\'en laisse aucune');

				if($withAccount) {

					UserObserverLib::logIn($eUser);

					$this->assertTrue($this->getLineByEmail($eDate, $email)['user']->is($eUser), $person.', décor : la connexion rattache la ligne');
					$this->assertEquals($new, $this->getSent($eDate, $email, $embed), $person.', inscrit sous son compte, aussi');

				}

				$this->assertEquals($embed === FALSE, str_contains($new, '/formations/'.$eDate['id'].'/:doLevel"'), $person.($embed ? ', l\'écran renvoie à l\'e-mail' : ', l\'écran porte la grille'));

				$levels[] = $this->getLevelAsked($new);

			}

			$this->assertEquals($levels[0], $levels[1], $case.', le niveau se demande de la même façon avec et sans compte');

		}

	}

	/**
	 * L'écran « envoyé » d'une inscription, tel que la vue de la route le rend, sans l'identifiant que
	 * `FormUi` tire au hasard pour chaque bouton.
	 */
	private function getSent(Date $eDate, string $email, bool $embed): string {

		$result = $this->enroll($eDate, $email, $embed ? ['embed' => '1'] : [], $data);

		if($this->assertEquals([\ViewAction::class, NULL], $result, 'l\'envoi de '.$email) === FALSE) {
			return '';
		}

		$sent = new DatePublicUi($data->eStructureCommunity, $data->eCommunity, $data->embed)->getSent($data->e);

		return preg_replace('/"field-[0-9a-f]+"/', '"field"', $sent);

	}

	/**
	 * La question du niveau dans l'écran « envoyé ».
	 */
	private function getLevelAsked(string $sent): string {

		$dom = new \DOMDocument();
		$dom->loadHTML('<?xml encoding="utf-8" ?>'.$sent, LIBXML_NOERROR);

		$node = new \DOMXPath($dom)->query('//*[@id="learning-public-level"]')->item(0);

		return ($this->assertTrue($node !== NULL, 'l\'écran demande le niveau') === FALSE) ? '' : $dom->saveHTML($node);

	}

	/**
	 * Une date à dix jours d'une formation au catalogue public, et ses deux objectifs.
	 *
	 * @return array{0: Date, 1: int[]}
	 */
	private function seedLevelDate(bool $first = TRUE): array {

		$this->actAs($this->eUserAdmin);

		[$eCourse] = $this->seedCatalog(first: $first);
		$eDate = $this->createDate($eCourse, 10);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/course:doUpdateDetails', [
			'id' => (string)$eCourse['id'],
			'objectiveList' => ['posted' => '1', 'id' => ['', ''], 'label' => self::LABELS],
		]), 'décor : les objectifs de la formation');

		return [DateLib::getById($eDate['id']), ObjectiveLib::getByCourse($eCourse)->getIds()];

	}

	/**
	 * L'envoi du formulaire de la page publique, par le compte connecté ou par un visiteur.
	 */
	private function enroll(Date $eDate, string $email, array $input = [], ?\stdClass &$data = NULL): array {

		return $this->executePage($this->getPath().'/formations/'.$eDate['id'].'/:doCreate', $input + [
			'firstName' => 'Zztest',
			'lastName' => 'Niveau',
			'email' => $email,
			'structureName' => 'zzTest structure',
			'structure' => '',
			'trainee' => DateEnrollment::FARMER,
			'commitment' => ['presence', 'cancel', 'conditions'],
		] + self::PERSONAL, data: $data);

	}

	/**
	 * @return array<string, \user\User> Personne de connecté, puis un compte.
	 */
	private function getOnlineCases(): array {

		$this->actAs($this->eUserAdmin);

		return ['visiteur' => new \user\User(), 'compte' => $this->createPerson()];

	}

	private function answer(Date $eDate, array $rating, array $input = []): array {
		return $this->executePage($this->getPath().'/formations/'.$eDate['id'].'/:doLevel', ['rating' => $rating] + $input);
	}

	private function getLevels(DateEnrollment $eDateEnrollment): array {
		return ObjectiveAnswerLib::getBeforeByDateEnrollment($eDateEnrollment)->makeArray(fn(ObjectiveAnswer $e) => $e['rating'], preserveKeys: TRUE);
	}

	private function toLevels(array $rating): array {
		return array_map(intval(...), $rating);
	}

	private function getLineByEmail(Date $eDate, string $email): DateEnrollment {

		return DateEnrollment::model()
			->select(DateEnrollment::getSelection())
			->whereDate($eDate)
			->whereEmail($email)
			->get();

	}

	private function getPath(): string {
		return 'reseau/'.\structure\CommunityLib::getByStructure($this->eStructureNetwork)['fqn'];
	}

}
?>
