<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * Les dates d'une formation, écrites pareil sur la page publique du réseau, à côté d'une date et sur
 * la fiche de la formation (`DateUi::getRows()`) : celles où l'on peut s'inscrire d'abord, ce qu'elles
 * ont en commun dit une fois, et leurs prix sur la tête de la fiche ou sur chacune, jamais les deux.
 * La fiche d'une formation sans date et le geste du visiteur sur ses leçons en font partie.
 *
 * La place des autres dates sous une date annulée tient à la feuille de style et se juge à l'écran.
 *
 * Lancement : dev/test package=learning file=DateRow
 */
class DateRowTest extends LearningDateFixtureTest {

	/**
	 * Une date complète et une date en pause passent après les deux dates ouvertes, sur les trois pages.
	 * Qui a sa place à la date en pause la lit à son jour : elle n'est pas close pour lui.
	 */
	public function testClosedDatesComeLast(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseCatalog();

		[$eDateComplete, $eDateOpen, $eDatePaused, $eDateLater] = $this->createDates($eCourse, [10, 20, 30, 40]);

		$this->complete($eDateComplete);

		// Avant la pause, qui n'ôte pas sa place à qui l'a déjà.
		$eUser = $this->createPerson();
		$this->enrollConfirmed(DateLib::getById($eDatePaused['id']), $eUser);

		$this->pause($eDatePaused);

		$this->actAs(new \user\User());

		$expected = [$eDateOpen['id'], $eDateLater['id'], $eDateComplete['id'], $eDatePaused['id']];

		$this->assertEquals($expected, array_values($this->getFicheData($eCourse)->cDate->getIds()), 'la fiche de la formation');
		$this->assertEquals($expected, array_values($this->getListed($eCourse)['cDate']->getIds()), 'la carte du réseau');
		$this->assertEquals(array_slice($expected, 1), array_values($this->getDateData($eDateOpen)->cDateOther->getIds()), 'les autres dates de la première date ouverte');
		$this->assertEquals([$eDateOpen['id'], $eDateLater['id'], $eDatePaused['id']], array_values($this->getDateData($eDateComplete)->cDateOther->getIds()), 'les autres dates d\'une date complète');

		$this->actAs($eUser);

		$this->assertEquals([$eDateOpen['id'], $eDatePaused['id'], $eDateLater['id'], $eDateComplete['id']], array_values($this->getFicheData($eCourse)->cDate->getIds()), 'qui a sa place à la date en pause la lit à son jour');

		$this->actAs($this->eUserAdmin);

	}

	/**
	 * Le titre de la carte mène à la première date où l'on peut s'inscrire, même quand une date
	 * complète la précède au calendrier. Une date annulée ne compte pas.
	 */
	public function testCardTitleLeadsToFirstOpenDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseCatalog();

		[$eDateComplete, $eDateOpen, $eDateLater] = $this->createDates($eCourse, [10, 20, 30]);

		$this->assertEquals($this->getPublicUrl($eDateComplete), $this->getTitleUrl($eCourse), 'la première, tant qu\'elle a des places');

		$this->complete($eDateComplete);

		$this->assertEquals($this->getPublicUrl($eDateOpen), $this->getTitleUrl($eCourse), 'complète, la suivante');

		$this->pause($eDateOpen);
		$this->pause($eDateLater);

		$this->assertEquals($this->getPublicUrl($eDateComplete), $this->getTitleUrl($eCourse), 'aucune n\'inscrit plus, la première du calendrier');

	}

	/**
	 * Une date pleine se propose encore quand elle a une liste d'attente, ou quand l'organisme inscrit
	 * sur son site, où il tient ses places.
	 */
	public function testFullDateStaysOpen(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseCatalog();

		$eDate = $this->createDate($eCourse, 10);
		$this->complete($eDate);

		$eDateFiche = $this->getFicheDates($eCourse)->first();

		$this->assertTrue($eDateFiche->isComplete(), 'décor : la date est complète');
		$this->assertTrue($eDateFiche->isClosedToUser(), 'sans liste d\'attente, elle est close');

		// Posé sur la formation lue : le site de l'organisme change l'état d'une date, pas ses places, et
		// le formulaire qui l'écrit n'est pas en cause.
		$eDateFiche['course']['externalOnly'] = TRUE;
		$eDateFiche['course']['externalUrl'] = 'https://organisme.example.org/zztest';

		$this->assertFalse($eDateFiche->isClosedToUser(), 'inscrite chez l\'organisme, elle se propose');

		$this->customizeDate($eDate, ['funding' => new \Set(Course::VIVEA), 'seats' => 1, 'waitingList' => TRUE]);

		$eDateFiche = $this->getFicheDates($eCourse)->first();

		$this->assertEquals(0, $eDateFiche['remaining'], 'décor : elle n\'a plus de place');
		$this->assertFalse($eDateFiche->isClosedToUser(), 'avec une liste d\'attente, elle se propose');

	}

	/**
	 * Les heures et le lieu que toutes les dates partagent se disent une fois, au-dessus des rangs, et
	 * reviennent sur chacune dès que l'une d'elles diffère. Une date seule porte les siens.
	 */
	public function testCommonLinesAreSaidOnce(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseCatalog();

		[$eDate, $eDateLater] = $this->createDates($eCourse, [10, 20]);

		$cDate = $this->getFicheDates($eCourse);
		$lines = implode('<br/>', DateUi::getLines($cDate->first()));

		$this->assertTrue($lines !== '', 'décor : une date a ses heures et son lieu');

		[$common, $rows] = DateUi::getRows($cDate, fn(Date $eDate): string => '');

		$this->assertEquals(2, count($rows), 'un rang par date');
		$this->assertTrue(str_contains($common, $lines), 'les mêmes heures et le même lieu, dits au-dessus');
		$this->assertEquals([FALSE, FALSE], array_map(fn(string $row): bool => str_contains($row, $lines), $rows), 'et sur aucun rang');

		$this->moveDate($eDateLater, 20, '14:00:00');

		$cDate = $this->getFicheDates($eCourse);

		[$common, $rows] = DateUi::getRows($cDate, fn(Date $eDate): string => '');

		$this->assertEquals('', $common, 'une autre heure, plus rien au-dessus');

		$linesLater = implode('<br/>', DateUi::getLines($this->getFicheDate($cDate, $eDateLater)));

		$this->assertTrue($linesLater !== $lines, 'décor : la seconde a d\'autres heures');
		$this->assertEquals([[TRUE, FALSE], [FALSE, TRUE]], array_map(fn(string $row): array => [str_contains($row, $lines), str_contains($row, $linesLater)], $rows), 'chaque rang dit les siennes');

		[$common, $rows] = DateUi::getRows($cDate->find(fn(Date $eDateFound): bool => $eDateFound->is($eDate)), fn(Date $eDate): string => '');

		$this->assertEquals('', $common, 'une date seule n\'a rien en commun');
		$this->assertTrue(str_contains($rows[0], $lines), 'et dit ses heures');

	}

	/**
	 * Sur la fiche, qui a sa place à une visio lit sous sa date ce que les heures dites au-dessus ne
	 * disent pas : le lien qui lui sera envoyé, puis ce lien. Ses heures ni « En visio » ne reviennent, et
	 * l'autre date n'ajoute rien.
	 */
	public function testEnrolledReadsWhatCommonLinesLack(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seed(Course::REMOTE);

		$this->assertEquals([], $this->shareNetwork($eCourse), 'décor : la formation est ouverte au réseau');

		[$eDate] = $this->createDates($eCourse, [10, 20]);

		$eUser = $this->createPerson();
		$this->enrollConfirmed(DateLib::getById($eDate['id']), $eUser);

		$hours = '9:00';
		$mode = DateUi::getWhere(DateLib::getById($eDate['id']));
		$link = 'href="https://visio.example.org/zztest"';

		foreach(['awaited' => FALSE, 'mailed' => TRUE] as $state => $isMailed) {

			if($isMailed) {
				$this->actAs($this->eUserAdmin);
				$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/date:doSendLink', ['id' => (string)$eDate['id']]), 'décor : le lien part');
			}

			$this->actAs($eUser);

			$cDate = $this->getFicheData($eCourse)->cDate;
			$eDateEnrollment = $this->getFicheDate($cDate, $eDate)['eDateEnrollment'];

			$this->assertEquals([$isMailed === FALSE, $isMailed], [$eDateEnrollment->isLinkAwaited(), $eDateEnrollment->isLinkMailed()], 'décor : le lien de la personne, '.$state);

			[$common, $rows] = DateUi::getRows($cDate, fn(Date $eDate): string => '', forFiche: TRUE);
			[$commonVisitor, $rowsVisitor] = DateUi::getRows($cDate, fn(Date $eDate): string => '');

			$this->assertTrue(str_contains($common, $hours), 'les heures dites au-dessus, '.$state);
			$this->assertEquals($commonVisitor, $common, 'les mêmes pour tous, '.$state);
			$this->assertEquals([FALSE, FALSE], array_map(fn(string $row): bool => str_contains($row, $hours), $rows), 'et sur aucun rang, '.$state);
			$this->assertTrue(str_contains($common, $mode), 'la visio dite au-dessus, '.$state);
			$this->assertEquals([FALSE, FALSE], array_map(fn(string $row): bool => str_contains($row, $mode), $rows), 'et sur aucun rang, '.$state);
			$this->assertEquals([$isMailed, FALSE], array_map(fn(string $row): bool => str_contains($row, $link), $rows), 'le lien, '.$state);
			$this->assertEquals([FALSE, TRUE], [strip_tags($rows[0]) === strip_tags($rowsVisitor[0]), strip_tags($rows[1]) === strip_tags($rowsVisitor[1])], 'seul le rang de sa date en dit plus, '.$state);

		}

		$this->actAs($this->eUserAdmin);

	}

	/**
	 * Une visio sur deux jours : le lien se dit à venir tant qu'une séance n'a pas commencé, entre les deux aussi, et plus
	 * une fois la dernière ouverte, où personne ne l'enverra plus.
	 */
	public function testLinkAwaitedUntilTheLastSequenceStarts(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seed(Course::REMOTE);
		$eDate = $this->createDate($eCourse, 10);

		[$dayFirst, $dayLast] = [$this->day(10), $this->day(12)];

		$eDate = $this->writeSequences($eDate, [
			[$dayFirst.' 09:00:00', $dayFirst.' 17:00:00'],
			[$dayLast.' 09:00:00', $dayLast.' 17:00:00'],
		]);

		$eDateEnrollment = $this->enrollConfirmed($eDate, $this->createPerson());

		$awaited = [];

		foreach([$dayFirst.' 08:59:00', $dayFirst.' 10:00:00', $dayLast.' 08:59:00', $dayLast.' 09:00:00', $dayLast.' 16:00:00'] as $now) {

			$this->setClock($now);

			$eDateEnrollment['date'] = DateLib::getById($eDate['id']);
			$this->assertTrue($eDateEnrollment['date']->isLinkOpen(), 'décor : le '.$now.', la date n\'est pas finie');

			$awaited[] = $eDateEnrollment->isLinkAwaited();

		}

		$this->assertEquals([TRUE, TRUE, TRUE, FALSE, FALSE], $awaited, 'avant, pendant la première séance, avant la seconde, à son ouverture, pendant');

	}

	/**
	 * À 0 € avec un financeur nommé, le prix du public financé se dit « Financé » partout où une date
	 * l'écrit : la carte du catalogue, la tête de la fiche et la page de la date. Sans financeur, ou
	 * gratuite pour tous, elle se dit « Gratuit ».
	 */
	public function testFundedAmount(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseCatalog();
		$eDate = $this->createDate($eCourse, 10);

		$free = CourseUi::getAmount(0.0);

		$this->customizeDate($eDate, ['priceFunded' => 0.0, 'price' => 350.0, 'funding' => new \Set(Course::VIVEA)]);

		[$funded, $reserve] = CourseUi::getFundedAmount(DateLib::getById($eDate['id']));

		$this->assertTrue($funded !== $free and $reserve !== '', 'le montant ne se dit pas gratuit, et porte sa réserve');

		foreach($this->getPriceScreens($eCourse, $eDate) as $where => $h) {
			$this->assertEquals([TRUE, FALSE], [str_contains($h, $funded), str_contains($h, $free)], 'financé, '.$where);
		}

		$this->customizeDate($eDate, ['priceFunded' => 0.0, 'price' => 350.0, 'funding' => NULL]);

		$this->assertEquals([$free, ''], CourseUi::getFundedAmount(DateLib::getById($eDate['id'])), 'sans financeur nommé, personne ne le finance');

		foreach($this->getPriceScreens($eCourse, $eDate) as $where => $h) {
			$this->assertEquals([FALSE, TRUE], [str_contains($h, $funded), str_contains($h, $free)], 'sans financeur, '.$where);
		}

		$this->customizeDate($eDate, ['priceFunded' => 0.0, 'price' => 0.0, 'funding' => NULL]);

		foreach($this->getPriceScreens($eCourse, $eDate) as $where => $h) {
			$this->assertEquals([FALSE, TRUE], [str_contains($h, $funded), str_contains($h, $free)], 'gratuite pour tous, '.$where);
		}

	}

	/**
	 * Le prix que toutes les dates partagent se lit dans la tête de la fiche et sur aucune d'elles. Dès
	 * que l'une a le sien, la tête se tait et chaque date dit le sien.
	 */
	public function testPriceIsSaidByHeadOrByEachDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseCatalog();

		[$eDate, $eDateLater] = $this->createDates($eCourse, [10, 20]);

		$this->customizeDate($eDate, ['price' => 90.0]);
		$this->customizeDate($eDateLater, ['price' => 90.0]);

		[$price, $priceLater] = [CourseUi::getAmount(90.0), CourseUi::getAmount(60.0)];

		$this->assertEquals([[TRUE, FALSE], [FALSE, FALSE]], $this->getPriceSaid($eCourse, [$price, $priceLater]), 'au même prix, la tête seule');

		$this->customizeDate($eDateLater, ['price' => 60.0]);

		$this->assertEquals([[FALSE, FALSE], [TRUE, TRUE]], $this->getPriceSaid($eCourse, [$price, $priceLater]), 'à deux prix, chaque date');

	}

	/**
	 * Une formation à dates sans aucune date à venir le dit sur sa fiche et mène aux formations du
	 * réseau. Celle qui en a une ne le dit pas, même à qui n'en lit aucune : dépubliée, la formation ne
	 * montre à un ancien stagiaire que ses dates, et la sienne est passée.
	 */
	public function testFicheWithoutDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseCatalog();

		$eCommunity = \structure\CommunityLib::getByStructure($this->eStructureNetwork);
		$link = 'href="'.DatePublicUi::urlList($eCommunity).'"';

		$this->actAs(new \user\User());

		$data = $this->getFicheData($eCourse);

		$this->assertTrue($data->eCourse['withoutDate'], 'aucune date, la fiche le sait');
		$this->assertTrue(str_contains($this->renderFiche($data, FALSE), $link), 'et mène aux formations du réseau');

		$this->actAs($this->eUserAdmin);
		$eDate = $this->createDate($eCourse, 10);
		$this->actAs(new \user\User());

		$data = $this->getFicheData($eCourse);

		$this->assertFalse($data->eCourse['withoutDate'], 'une date à venir');
		$this->assertFalse(str_contains($this->renderFiche($data, FALSE), $link), 'le lien n\'a plus lieu d\'être');

		$eUser = $this->createPerson();
		$this->enrollConfirmed(DateLib::getById($eDate['id']), $eUser);

		$this->actAs($this->eUserAdmin);

		$this->moveDate($eDate, -5);
		$this->createDate($eCourse, 20);

		$fw = new \FailWatch();

		$eCourseDraft = $this->getCourse($eCourse['id']);
		$eCourseDraft->build(['status'], ['status' => Course::DRAFT]);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('dépublication refusée : '.json_encode($fw->get())));

		CourseLib::update($eCourseDraft, ['status']);

		$this->actAs($eUser);

		$data = $this->getFicheData($eCourse);

		$this->assertEquals([], $data->cDate->getIds(), 'dépubliée, l\'ancien stagiaire n\'a plus de date à lire');
		$this->assertFalse($data->eCourse['withoutDate'], 'et la formation en a toujours une');

		$this->actAs($this->eUserAdmin);

	}

	/**
	 * Le réseau des tutoriels n'a pas de page publique de ses formations : la fiche n'y mène pas.
	 */
	public function testFicheWithoutDateInTutorialNetwork(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseCatalog();

		$structureTutorialInitial = LearningSetting::$structureTutorial;
		LearningSetting::$structureTutorial = $this->eStructureNetwork['id'];

		$this->actAs(new \user\User());

		try {
			$data = $this->getFicheData($eCourse);
		} finally {
			LearningSetting::$structureTutorial = $structureTutorialInitial;
			$this->actAs($this->eUserAdmin);
		}

		$this->assertTrue($data->eCourse['withoutDate'], 'aucune date');
		$this->assertTrue($data->eCourse['eCommunity']->empty(), 'et aucune page où mener');

	}

	/**
	 * Le visiteur d'une formation à dates commence les leçons depuis le programme, une seule fois, et
	 * sa tête ne l'y mène pas : le geste de la fiche est le choix d'une date. Inscriptions en pause, une
	 * leçon qui demande un compte ne mène nulle part.
	 */
	public function testVisitorStartsFromProgram(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseCatalog();
		$this->createDate($eCourse, 10);

		$this->actAs(new \user\User());

		$data = $this->getFicheData($eCourse);

		$this->assertTrue($data->eCourse['eLessonFirst']->notEmpty(), 'décor : une première leçon');

		$this->assertEquals([FALSE, TRUE], $this->getStarts($data), 'le programme mène à la première leçon, la tête non');

		// Posée sur la formation lue : c'est l'effet de la pause sur la fiche qui est éprouvé.
		$data->eCourse['enrollmentPaused'] = TRUE;
		$data->eCourse['open'] = FALSE;

		$this->assertEquals([FALSE, FALSE], $this->getStarts($data), 'en pause, ni l\'un ni l\'autre');

		$data->eCourse['open'] = TRUE;

		$this->assertEquals([FALSE, TRUE], $this->getStarts($data), 'en lecture libre, la pause ne ferme pas les leçons');

		$this->actAs($this->eUserAdmin);

	}

	/**
	 * La formation du décor, retenue au catalogue : c'est lui qui ouvre sa fiche au visiteur.
	 */
	private function seedCourseCatalog(): Course {

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		// Sans la demande du réseau, qui exige une date à venir que le décor n'a pas encore semée.
		$eCourse['catalog'] = Course::ACCEPTED;
		CourseLib::updateCatalog($eCourse);

		return $this->getCourse($eCourse['id']);

	}

	/**
	 * @param int[] $offsets
	 * @return Date[]
	 */
	private function createDates(Course $eCourse, array $offsets): array {
		return array_map(fn(int $offset): Date => $this->createDate($eCourse, $offset), $offsets);
	}

	private function pause(Date $eDate): void {

		$eDate = DateLib::getById($eDate['id']);

		$fw = new \FailWatch();

		$eDate->build(['enrollmentPaused'], ['enrollmentPaused' => '1']);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('pause refusée : '.json_encode($fw->get())));

		DateLib::update($eDate, ['enrollmentPaused']);

	}

	private function getPath(): string {
		return 'reseau/'.\structure\CommunityLib::getByStructure($this->eStructureNetwork)['fqn'].'/formations';
	}

	private function getData(string $path): \stdClass {

		$data = $this->executeView($path, []);

		if($data instanceof \stdClass) {
			return $data;
		}

		throw new \Exception($path.' ne s\'ouvre pas : '.$data);

	}

	private function getFicheData(Course $eCourse): \stdClass {
		return $this->getData('formation/'.$eCourse['id']);
	}

	private function getDateData(Date $eDate): \stdClass {
		return $this->getData($this->getPath().'/'.$eDate['id']);
	}

	/** La formation telle que la page publique du réseau la prépare. */
	private function getListed(Course $eCourse): Course {

		$eCourseListed = $this->getData($this->getPath())->cCourseDated->find(fn(Course $eCourseFound): bool => $eCourseFound->is($eCourse))->first();

		if($eCourseListed === NULL) {
			throw new \Exception('la formation '.$eCourse['id'].' n\'est pas sur la page du réseau');
		}

		return $eCourseListed;

	}

	private function getUi(): DatePublicUi {

		$eStructureCommunity = \structure\StructureLib::getById($this->eStructureNetwork['id']);

		return new DatePublicUi($eStructureCommunity, \structure\CommunityLib::getByStructure($eStructureCommunity), FALSE);

	}

	private function getPublicUrl(Date $eDate): string {
		return DatePublicUi::urlDate(\structure\CommunityLib::getByStructure($this->eStructureNetwork), $eDate);
	}

	/** L'adresse où mène le titre de la carte, lue par un visiteur, NULL sans lien. */
	private function getTitleUrl(Course $eCourse): ?string {

		$this->actAs(new \user\User());

		$h = $this->getUi()->getList(new \Collection([$eCourse['id'] => $this->getListed($eCourse)]));

		$this->actAs($this->eUserAdmin);

		return (preg_match('#<h3[^>]*><a href="([^"]*)">#', $h, $matches) === 1) ? $matches[1] : NULL;

	}

	/** Les dates de la fiche, lues par un visiteur. */
	private function getFicheDates(Course $eCourse): \Collection {

		$this->actAs(new \user\User());

		$cDate = $this->getFicheData($eCourse)->cDate;

		$this->actAs($this->eUserAdmin);

		return $cDate;

	}

	private function getFicheDate(\Collection $cDate, Date $eDate): Date {
		return $cDate->find(fn(Date $eDateFound): bool => $eDateFound->is($eDate))->first();
	}

	/**
	 * Les écrans qui disent à un visiteur le prix de la seule date d'une formation.
	 *
	 * @return array<string, string>
	 */
	private function getPriceScreens(Course $eCourse, Date $eDate): array {

		$this->actAs(new \user\User());

		$data = $this->getFicheData($eCourse);
		$eDateFiche = $data->cDate->first();

		$dataDate = $this->getDateData($eDate);
		$side = $this->getUi()->getSide($dataDate->e['date'], $dataDate->cDateOther, $dataDate->online);

		$this->actAs($this->eUserAdmin);

		return [
			'la carte du catalogue' => CourseUi::getCardAccess($data->eCourse),
			'la tête de la fiche' => CourseUi::getFicheAccess($data->eCourse),
			'la date sur la fiche' => DateUi::getPublicFigures($eDateFiche, forFiche: TRUE),
			'la page de la date' => $side,
		];

	}

	/**
	 * Pour chaque prix, si la tête de la fiche le dit, puis si la section des dates le dit.
	 *
	 * @param string[] $prices
	 * @return array{0: bool[], 1: bool[]}
	 */
	private function getPriceSaid(Course $eCourse, array $prices): array {

		$this->actAs(new \user\User());

		$data = $this->getFicheData($eCourse);

		$head = CourseUi::getFicheAccess($data->eCourse);
		$section = new DateUi()->getFicheSection($data->cDate);

		$this->actAs($this->eUserAdmin);

		return array_map(fn(string $h): array => array_map(fn(string $price): bool => str_contains($h, $price), $prices), [$head, $section]);

	}

	private function renderFiche(\stdClass $data, bool $isLogged): string {
		return new CourseUi()->getFiche($data->eCourse, $data->cChapter, $data->cStaff, $data->eEnrollment, $data->cProgress, $data->cStructure, $isLogged, $data->cDate);
	}

	/**
	 * Le lien de la première leçon en bouton, avant la section des dates, puis après.
	 *
	 * @return array{0: bool, 1: bool}
	 */
	private function getStarts(\stdClass $data): array {

		$h = $this->renderFiche($data, FALSE);
		$position = strpos($h, '<h2>'.s("Dates").'</h2>');

		if($position === FALSE) {
			throw new \Exception('la fiche n\'a pas de section « Dates »');
		}

		return array_map(
			fn(string $part): bool => str_contains($part, '>'.s("Lire la première leçon").'</a>'),
			[substr($h, 0, $position), substr($h, $position)]
		);

	}

}
?>
