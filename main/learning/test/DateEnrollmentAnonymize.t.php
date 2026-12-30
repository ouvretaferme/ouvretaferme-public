<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * L'anonymisation des inscriptions d'un réseau `LearningSetting::ANONYMIZE_YEARS` ans après le dernier
 * jour de leur date (`DateEnrollmentLib::anonymizeAll()`) : seule la date du réseau de la liste finie
 * depuis plus longtemps perd l'identité, le compte et le diagnostic de ses lignes, qui gardent leur
 * date, leur présence et leur prix, et sa feuille d'émargement déposée s'efface ; une date plus
 * récente et un réseau hors de la liste ne changent pas, et un second passage ne reprend rien.
 *
 * Le décor est celui de `LearningDateFixtureTest`, dans la transaction du test. `anonymizeAll()` lit
 * toutes les dates de la liste : le réseau du décor y est seul le temps de la méthode.
 *
 * Lancement : dev/test package=learning file=DateEnrollmentAnonymize
 */
class DateEnrollmentAnonymizeTest extends LearningDateFixtureTest {

	const ANSWERS_LEVEL_1 = ['Q1a' => 4, 'Q1b' => 1, 'Q1c' => 2, 'Q3' => 1, 'Q4' => [2], 'TB' => 1, 'Q7' => [1, 0, 1, 1, 1], 'VM' => 1, 'V2' => 0, 'TB2' => 1, 'Q5' => [0, 2]];

	private array $structuresAnonymizedInitial;

	private array $hashesStored = [];

	public function setUp(): void {

		parent::setUp();

		$this->structuresAnonymizedInitial = LearningSetting::$structuresAnonymized;

	}

	public function tearDown(): void {

		LearningSetting::$structuresAnonymized = $this->structuresAnonymizedInitial;

		// Le stockage vit hors de la transaction du test : chaque fichier déposé en part ici.
		foreach($this->hashesStored as $hash) {
			\media\MediaSetting::$mediaDriver->delete(new \media\LearningDateSheetUi()->getBasenameByHash($hash));
		}

		$this->hashesStored = [];

		parent::tearDown();

	}

	/**
	 * Un diagnostic du compte pour le réseau, fait au jour `$createdAt`.
	 */
	private function createDiagnostic(\user\User $eUser, string $createdAt, \structure\Structure $eStructureCommunity = new \structure\Structure()): Diagnostic {

		$e = new Diagnostic([
			'community' => $eStructureCommunity->empty() ? $this->eStructureNetwork : $eStructureCommunity,
			'user' => $eUser,
			'step' => 'Q5',
		]);

		$fw = new \FailWatch();

		$e->build(['answers'], ['answers' => self::ANSWERS_LEVEL_1]);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('diagnostic refusé : '.json_encode($this->getFails($fw))));

		DiagnosticLib::create($e);

		// Sans `build()` : aucun écran n'écrit la date d'un diagnostic, que le test recule pour l'âge voulu.
		$e['createdAt'] = $createdAt;
		DiagnosticLib::update($e, ['createdAt']);

		return $e;

	}

	/**
	 * Une feuille signée déposée sur la date, par le chemin de `page/dateSheet.p.php`.
	 */
	private function uploadSheet(Date $eDate): DateSheet {

		$eDate = DateLib::getById($eDate['id']);

		$eDateSheet = new DateSheet([
			'date' => $eDate,
			'course' => $eDate['course'],
		]);

		$fw = new \FailWatch();

		$eDateSheet->build(DateSheetLib::getPropertiesCreate(), ['name' => 'Feuille'], new \PropertyList('create'));

		DateSheetLib::upload($eDateSheet, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('feuille refusée : '.json_encode($this->getFails($fw))));

		$this->hashesStored[] = $eDateSheet['hash'];

		return $eDateSheet;

	}

	private function existsSheet(DateSheet $eDateSheet): bool {
		return DateSheet::model()->whereId($eDateSheet)->exists();
	}

	public function testAnonymize(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$daysOld = -(LearningSetting::ANONYMIZE_YEARS * 366 + 30);

		$eDateOld = $this->createDate($eCourse, $daysOld);
		$eDateRecent = $this->createDate($eCourse, -1100);

		$eUser = $this->createPerson();

		$eDateEnrollmentOld = $this->enrollConfirmed($eDateOld, $eUser);
		$eDateEnrollmentPublic = $this->enrollPublicConfirmed($eDateOld, 'zztest.anonymisation-publique@example.org');
		$eDateEnrollmentRecent = $this->enrollConfirmed($eDateRecent, $eUser);

		DateEnrollmentLib::attend($eDateEnrollmentOld);

		// Sans `build()` : le diagnostic s'attache à l'inscription par la page publique, que le test ne rejoue pas.
		$eDiagnosticOld = $this->createDiagnostic($eUser, $this->day($daysOld - 10).' 10:00:00');
		$eDateEnrollmentOld['diagnostic'] = $eDiagnosticOld;
		DateEnrollmentLib::update($eDateEnrollmentOld, ['diagnostic']);

		$eDiagnosticRecent = $this->createDiagnostic($eUser, $this->day(-1110).' 10:00:00');
		$eDateEnrollmentRecent['diagnostic'] = $eDiagnosticRecent;
		DateEnrollmentLib::update($eDateEnrollmentRecent, ['diagnostic']);

		$eDateEnrollmentOld = $this->getLine($eDateEnrollmentOld['id']);

		$eDateSheetOld = $this->uploadSheet($eDateOld);
		$eDateSheetRecent = $this->uploadSheet($eDateRecent);

		// Un réseau hors de la liste : ses dates ne changent pas, aussi vieilles soient-elles.
		LearningSetting::$structuresAnonymized = [\structure\FixtureLib::G2];

		DateEnrollmentLib::anonymizeAll();
		DateSheetLib::purgeAnonymized();

		$this->assertTrue($this->getLine($eDateEnrollmentOld['id'])['anonymizedAt'] === NULL, 'réseau hors de la liste : la ligne garde son identité');
		$this->assertTrue($this->existsSheet($eDateSheetOld), 'réseau hors de la liste : la feuille reste');

		LearningSetting::$structuresAnonymized = [$this->eStructureNetwork['id']];

		$this->assertTrue(DateEnrollmentLib::anonymizeAll() >= 2, 'les deux lignes de la date ancienne au moins');
		$this->assertTrue(DateSheetLib::purgeAnonymized() >= 1, 'la feuille de la date ancienne au moins');

		$this->assertFalse($this->existsSheet($eDateSheetOld), 'la feuille de la date ancienne est effacée');
		$this->assertEquals(\media\Media::DELETED, \media\Media::model()->select('status')->whereHash($eDateSheetOld['hash'])->get()['status'], 'avec son fichier');
		$this->assertTrue($this->existsSheet($eDateSheetRecent), 'la feuille de la date récente reste');

		$eDateEnrollmentAfter = $this->getLine($eDateEnrollmentOld['id']);

		$this->assertTrue($eDateEnrollmentAfter['anonymizedAt'] !== NULL, 'la ligne ancienne est anonymisée');
		$this->assertTrue($eDateEnrollmentAfter['user']->empty(), 'son compte est détaché');
		$this->assertTrue($eDateEnrollmentAfter['diagnostic']->empty(), 'son diagnostic est détaché');
		$this->assertEquals([NULL, NULL, NULL, NULL, NULL], [$eDateEnrollmentAfter['firstName'], $eDateEnrollmentAfter['lastName'], $eDateEnrollmentAfter['email'], $eDateEnrollmentAfter['phone'], $eDateEnrollmentAfter['token']], 'son identité est vidée');
		$this->assertTrue($eDateEnrollmentAfter->isAnonymized(), 'elle se lit anonymisée');
		$this->assertEquals('', $eDateEnrollmentAfter->getLastName(), 'sans nom pour un tri ou un export');

		$this->assertEquals(
			[$eDateEnrollmentOld['date']['id'], $eDateEnrollmentOld['status'], $eDateEnrollmentOld['attendedAt'], $eDateEnrollmentOld['price'], $eDateEnrollmentOld['trainee']],
			[$eDateEnrollmentAfter['date']['id'], $eDateEnrollmentAfter['status'], $eDateEnrollmentAfter['attendedAt'], $eDateEnrollmentAfter['price'], $eDateEnrollmentAfter['trainee']],
			'la ligne garde sa date, son état, sa présence, son prix et son statut'
		);

		$this->assertTrue($eDateEnrollmentOld['attendedAt'] !== NULL, 'la présence pointée reste pointée');

		$eDateEnrollmentPublicAfter = $this->getLine($eDateEnrollmentPublic['id']);
		$this->assertEquals([NULL, NULL, NULL], [$eDateEnrollmentPublicAfter['firstName'], $eDateEnrollmentPublicAfter['email'], $eDateEnrollmentPublicAfter['token']], 'la ligne sans compte perd aussi son identité et son jeton');

		$this->assertTrue(DiagnosticLib::getById($eDiagnosticOld['id'])->empty(), 'le diagnostic que seule la ligne ancienne gardait est effacé');
		$this->assertTrue(DiagnosticLib::getById($eDiagnosticRecent['id'])->notEmpty(), 'le diagnostic de la ligne récente reste');

		$eDateEnrollmentRecentAfter = $this->getLine($eDateEnrollmentRecent['id']);
		$this->assertTrue($eDateEnrollmentRecentAfter['anonymizedAt'] === NULL, 'la date finie depuis moins longtemps ne change pas');
		$this->assertTrue($eDateEnrollmentRecentAfter['user']->is($eUser), 'elle garde son compte');
		$this->assertTrue($eDateEnrollmentRecentAfter['diagnostic']->is($eDiagnosticRecent), 'et son diagnostic');

		DateEnrollmentLib::anonymizeAll();

		$this->assertEquals($eDateEnrollmentAfter['anonymizedAt'], $this->getLine($eDateEnrollmentOld['id'])['anonymizedAt'], 'un second passage ne reprend pas la ligne');
		$this->assertFalse(DateEnrollmentLib::anonymize($eDateEnrollmentAfter), 'une ligne déjà anonymisée rend FALSE');

	}

	/**
	 * Un diagnostic qu'aucune inscription ne garde s'efface quand il a l'âge, même si la personne ne
	 * s'est jamais inscrite ; un diagnostic plus récent et celui d'un réseau hors de la liste restent.
	 */
	public function testDiagnostics(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$daysOld = -(LearningSetting::ANONYMIZE_YEARS * 366 + 30);

		$eUser = $this->createPerson();

		$eDiagnosticOld = $this->createDiagnostic($eUser, $this->day($daysOld).' 10:00:00');
		$eDiagnosticRecent = $this->createDiagnostic($eUser, $this->day(-1100).' 10:00:00');
		$eDiagnosticOther = $this->createDiagnostic($eUser, $this->day($daysOld).' 10:00:00', $this->getCommunity(self::COMMUNITY_EDUCATION));

		LearningSetting::$structuresAnonymized = [$this->eStructureNetwork['id']];

		$this->assertTrue(DiagnosticLib::purgeAnonymized() >= 1, 'le diagnostic ancien au moins');

		$this->assertTrue(DiagnosticLib::getById($eDiagnosticOld['id'])->empty(), 'le diagnostic ancien sans inscription est effacé');
		$this->assertTrue(DiagnosticLib::getById($eDiagnosticRecent['id'])->notEmpty(), 'le diagnostic plus récent reste');
		$this->assertTrue(DiagnosticLib::getById($eDiagnosticOther['id'])->notEmpty(), 'le diagnostic d\'un réseau hors de la liste reste');

	}

	/**
	 * La page jouée comme `executeView()`, mais qui rend les données préparées quelle que soit l'action
	 * levée : la liste des inscrits répond par une `CommunityAction`, pas par une vue.
	 */
	private function prepare(string $path, array $input): \stdClass {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		[$getInitial, $requestInitial] = [$_GET, $_REQUEST];
		[$_GET, $_REQUEST] = [$input, $input];

		$data = new \stdClass();

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, $path), $data);
		} catch(\Action) {
		} finally {
			[$_GET, $_REQUEST] = [$getInitial, $requestInitial];
		}

		return $data;

	}

	/**
	 * Une ligne anonymisée se rend sans erreur dans la liste des inscrits, la fiche, l'export et la
	 * feuille d'émargement, et aucun de ces rendus ne porte plus le nom ni l'adresse de la personne.
	 */
	public function testScreens(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$eDate = $this->createDate($eCourse, -(LearningSetting::ANONYMIZE_YEARS * 366 + 30));

		$eDateEnrollmentAccount = $this->enrollConfirmed($eDate, $this->createPerson());
		$eDateEnrollmentPublic = $this->enrollPublicConfirmed($eDate, 'zztest.anonymisation-ecrans@example.org');

		DateEnrollmentLib::attend($eDateEnrollmentAccount);
		DateEnrollmentLib::attend($eDateEnrollmentPublic);

		LearningSetting::$structuresAnonymized = [$this->eStructureNetwork['id']];

		DateEnrollmentLib::anonymizeAll();

		$personal = ['zzTest', 'Stagiaire', 'Zztest', 'Public', 'example.org'];
		$hasPersonal = fn(string $content): bool => array_filter($personal, fn(string $value) => str_contains($content, $value)) !== [];

		$this->actAs($this->eUserAdmin);

		$data = $this->prepare('formation/date/'.$eDate['id'], ['id' => (string)$eDate['id']]);
		$ui = new DateEnrollmentUi();
		$list = $ui->getList($data->eDate, $data->cDateEnrollment, $data->publicUrl).$ui->getFollow($data->eDate, $data->cDateEnrollment).$ui->getCanceledList($data->eDate, $data->cDateEnrollment);
		$this->assertFalse($hasPersonal($list), 'la liste des inscrits ne nomme personne');

		DateEnrollmentLib::fillExport($data->eDate, $data->cDateEnrollment);
		$export = json_encode($ui->getExport($data->eDate, $data->cDateEnrollment));
		$this->assertFalse($hasPersonal($export), 'l\'export ne nomme personne');

		foreach([$eDateEnrollmentAccount, $eDateEnrollmentPublic] as $eDateEnrollment) {

			$dataGet = $this->prepare('learning/dateEnrollment:get', ['id' => (string)$eDateEnrollment['id']]);
			$fiche = $ui->get($dataGet->e);
			$this->assertFalse($hasPersonal($fiche->body.$fiche->title), 'la fiche ne nomme personne');
			$this->assertFalse($dataGet->e->acceptPresenceAttestation(), 'aucune attestation de présence ne se délivre sans nom');

		}

		$eDate = DateLib::getById($eDate['id']);
		$sheet = new SheetUi()->get($eDate, DateEnrollmentLib::getConfirmedByDate($eDate), StaffLib::getByCourse($eDate['course']), \structure\StructureLib::getById($eDate['course']['community']), DateLib::getHalfDays($eDate), \Clock::date());
		// La feuille porte le nom de la formation et le titre « Stagiaires » : elle se lit sur les noms entiers.
		$this->assertEquals([], array_values(array_filter(['zzTest Stagiaire', 'Zztest Public', 'example.org'], fn(string $value) => str_contains($sheet, $value))), 'la feuille d\'émargement ne nomme personne');

	}

}
?>
