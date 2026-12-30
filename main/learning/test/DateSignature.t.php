<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * L'émargement électronique d'une date en présentiel (décidé le 2026-12-18) : le mode qui se fige à la
 * première signature, la demi-journée qui s'ouvre à son heure, la signature par le lien personnel ou par
 * le nom et le code, le rattrapage à son heure réelle, la présence pointée par la signature puis nommée
 * par la clôture, la raison que donnent le lien et le QR code quand plus rien ne se signe (décidé le
 * 2026-12-23), le journal qui ne s'écrit qu'à la suite, l'empreinte de la feuille scellée et la purge
 * des dates anonymisées.
 *
 * Le décor est celui des dates (`LearningDateFixture.t.php`), dans la transaction de chaque test, son
 * réseau mis dans `LearningSetting::$structuresSigning` le temps de la méthode. Les e-mails ne partent pas
 * (`MailSetting::$devSendOnly`). Les essais du code se comptent dans Redis, vidés avant et après.
 *
 * Lancement : dev/test package=learning file=DateSignature
 */
class DateSignatureTest extends LearningDateFixtureTest {

	private array $structuresSigningInitial;

	// Les jours de la date, lus une fois : `day()` compte depuis l'horloge, que chaque test avance.
	private array $days = [];
	private array $structuresAnonymizedInitial;

	public function setUp(): void {

		parent::setUp();

		$this->structuresSigningInitial = LearningSetting::$structuresSigning;
		$this->structuresAnonymizedInitial = LearningSetting::$structuresAnonymized;

		\user\ThrottleLib::clear('learning-signing-ip', getIp());

	}

	public function tearDown(): void {

		LearningSetting::$structuresSigning = $this->structuresSigningInitial;
		LearningSetting::$structuresAnonymized = $this->structuresAnonymizedInitial;

		\user\ThrottleLib::clear('learning-signing-ip', getIp());

		parent::tearDown();

	}

	/**
	 * Une date de deux jours dans `$offset` jours, de 08:30 à 12:00 puis de 13:00 à 16:30, en électronique,
	 * avec deux personnes confirmées.
	 *
	 * @return array{0: Date, 1: DateEnrollment, 2: DateEnrollment}
	 */
	private function createSigningDate(int $offset = 1, bool $first = TRUE): array {

		[$eCourse] = $this->seedCourse(quiz: FALSE, first: $first);

		LearningSetting::$structuresSigning = [$this->eStructureNetwork['id']];

		$eDate = $this->createDate($eCourse, $offset);

		foreach(range(0, 6) as $shift) {
			$this->days[$offset + $shift] = $this->day($offset + $shift);
		}

		$eDateEnrollment1 = $this->enrollConfirmed($eDate, $this->createPerson());
		$eDateEnrollment2 = $this->enrollConfirmed($eDate, $this->createPerson());

		$eDate = $this->writeSequences(DateLib::getById($eDate['id']), [
			[$this->day($offset).' 08:30:00', $this->day($offset).' 12:00:00'],
			[$this->day($offset).' 13:00:00', $this->day($offset).' 16:30:00'],
			[$this->day($offset + 1).' 08:30:00', $this->day($offset + 1).' 12:00:00'],
		]);

		$this->actAs($this->eUserAdmin);

		$fw = new \FailWatch();

		DateLib::switchSigning($eDate, Date::ELECTRONIC);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('passage en électronique refusé : '.json_encode($this->getFails($fw))));

		return [DateLib::getById($eDate['id']), $this->getLine($eDateEnrollment1['id']), $this->getLine($eDateEnrollment2['id'])];

	}

	private function sign(DateEnrollment $eDateEnrollment, string $slotKey, string $via = DateSignature::LINK, ?string $strokes = '10,10 200,120;300,50'): array {

		$eDateEnrollment = $this->getLine($eDateEnrollment['id']);

		$e = new DateSignature();

		$fw = new \FailWatch();

		$e->build(DateSignatureLib::getPropertiesCreate(), ['strokes' => $strokes]);

		if($fw->ok()) {
			DateSignatureLib::sign($eDateEnrollment, $e, substr($slotKey, 0, 10), substr($slotKey, 11), $via);
		}

		return $this->getFailNames($fw);

	}

	private function buildCounter(string $strokes): DateSignature {

		$e = new DateSignature();

		$fw = new \FailWatch();

		$e->build(DateSignatureLib::getPropertiesCreate(), ['strokes' => $strokes]);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('contresignature refusée : '.json_encode($this->getFails($fw))));

		return $e;

	}

	private function getFailNames(\FailWatch $fw): array {
		return array_column($this->getFails($fw), 0);
	}

	private function getKey(int $offset, string $half): string {
		return DateSignature::getSlotKey($this->days[$offset], $half);
	}

	/**
	 * Le questionnaire de satisfaction ne se réserve aux présents qu'une fois la date finie : pendant les
	 * séances, la première signature en priverait toutes les personnes qui n'ont pas encore signé.
	 */
	public function testSurveyRecipients(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment1, $eDateEnrollment2] = $this->createSigningDate();

		$this->postSurveyQuestion('zzTest satisfaction');

		$this->setClock($this->days[1].' 09:00:00');
		$this->assertEquals([], $this->sign($eDateEnrollment1, $this->getKey(1, DateSignature::MORNING)), 'décor : une personne sur deux signe');
		$this->assertTrue($this->getLine($eDateEnrollment1['id'])->isAttended(), 'décor : sa signature la pointe');

		$readRecipients = function() use($eDate): array {

			$eDate = $this->prepareDate($eDate);
			DateEnrollmentLib::fillAttendedByDate(new \Collection([$eDate]));

			$ids = DateEnrollmentLib::getSurveyRecipients($eDate)->getIds();
			sort($ids);

			return [$eDate->countSurveyRecipients(), $ids];

		};

		$this->assertEquals([2, [$eDateEnrollment1['id'], $eDateEnrollment2['id']]], $readRecipients(), 'pendant les séances, les deux confirmées');

		$this->setClock($this->days[2].' 12:00:00');
		$this->assertEquals(2, $readRecipients()[0], 'à l\'heure de fin pile, encore les deux');

		$this->setClock($this->days[2].' 12:00:01');
		$this->assertEquals([1, [$eDateEnrollment1['id']]], $readRecipients(), 'la date finie, la seule personne qui a signé');

		$this->assertEquals(1, DateLib::sendSurvey($this->prepareDate($eDate), 1), 'un e-mail part');
		$this->assertTrue($this->getLine($eDateEnrollment1['id'])['surveyMailedAt'] !== NULL, 'à la personne qui a signé');
		$this->assertEquals(NULL, $this->getLine($eDateEnrollment2['id'])['surveyMailedAt'], 'et pas à l\'autre');

	}

	/**
	 * Les cases de la feuille : une par demi-journée de présentiel, ouverte à l'heure de sa séance, le
	 * matin coupé à 13:00 quand la séance continue l'après-midi.
	 */
	public function testSlots(): void {

		$eDate = new Date(['cDateSequence' => new \Collection([
			new DateSequence(['startAt' => '2027-02-15 08:30:00', 'endAt' => '2027-02-15 16:30:00', 'mode' => DateSequence::ONSITE, 'place' => 'Crest']),
			new DateSequence(['startAt' => '2027-02-16 14:00:00', 'endAt' => '2027-02-16 17:00:00', 'mode' => DateSequence::ONSITE, 'place' => 'Crest']),
			new DateSequence(['startAt' => '2027-02-17 09:00:00', 'endAt' => '2027-02-17 12:00:00', 'mode' => DateSequence::REMOTE, 'place' => NULL]),
		])]);

		$this->assertEquals([
			'2027-02-15-morning' => ['day' => '2027-02-15', 'half' => DateSignature::MORNING, 'startAt' => '2027-02-15 08:30:00', 'endAt' => '2027-02-15 13:00:00'],
			'2027-02-15-afternoon' => ['day' => '2027-02-15', 'half' => DateSignature::AFTERNOON, 'startAt' => '2027-02-15 13:00:00', 'endAt' => '2027-02-15 16:30:00'],
			'2027-02-16-afternoon' => ['day' => '2027-02-16', 'half' => DateSignature::AFTERNOON, 'startAt' => '2027-02-16 14:00:00', 'endAt' => '2027-02-16 17:00:00'],
		], DateSignatureLib::getSlots($eDate), 'une journée continue en deux cases, un après-midi seul, pas de case pour la visio');

	}

	/**
	 * Les demi-journées à venir d'une date, qui disent à la personne s'il lui reste à signer plus tard : une
	 * demi-journée en sort à l'heure où elle commence, et la dernière commencée n'en laisse aucune.
	 */
	public function testSlotsUpcoming(): void {

		$eDate = new Date(['cDateSequence' => new \Collection([
			new DateSequence(['startAt' => '2027-02-15 08:30:00', 'endAt' => '2027-02-15 16:30:00', 'mode' => DateSequence::ONSITE, 'place' => 'Crest']),
			new DateSequence(['startAt' => '2027-02-16 14:00:00', 'endAt' => '2027-02-16 17:00:00', 'mode' => DateSequence::ONSITE, 'place' => 'Crest']),
		])]);
		$eDate['slots'] = DateSignatureLib::getSlots($eDate);

		foreach([
			['2027-02-15 08:29:59', ['2027-02-15-morning', '2027-02-15-afternoon', '2027-02-16-afternoon'], 'avant la formation, toutes'],
			['2027-02-15 08:30:00', ['2027-02-15-afternoon', '2027-02-16-afternoon'], 'la première commence, elle n\'est plus à venir'],
			['2027-02-15 16:31:00', ['2027-02-16-afternoon'], 'le soir du premier jour, celle du lendemain'],
			['2027-02-16 14:00:00', [], 'la dernière commence, plus aucune'],
		] as [$now, $expected, $label]) {

			$this->setClock($now);
			$this->assertEquals($expected, array_keys($eDate->getSlotsUpcoming()), $label);

		}

	}

	/**
	 * La page de signature, quand rien n'est à signer, annonce l'heure de la prochaine demi-journée tant qu'il en
	 * reste une, puis plus aucune. Après une signature, elle rappelle le lien dans le même cas seulement.
	 */
	public function testPageAnnouncesTheNextSlot(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eDateEnrollment] = $this->createSigningDate();

		$eCommunity = \structure\CommunityLib::getByStructure(\structure\StructureLib::getById($this->eStructureNetwork['id']));

		$getEmpty = function(string $now) use($eDateEnrollment, $eCommunity): string {

			$this->setClock($now);

			$e = $this->getLine($eDateEnrollment['id']);
			DateSignatureLib::fillTodo($e);

			return new DateSignatureUi()->getSign($e, $eCommunity, 'zzTest réseau', [], NULL);

		};

		$getSigned = function(string $now) use($eDateEnrollment, $eCommunity): string {

			$this->setClock($now);

			$e = $this->getLine($eDateEnrollment['id']);
			DateSignatureLib::fillTodo($e);

			return new DateSignatureUi()->getSigned(new DateSignature(['signedAt' => $this->days[1].' 09:00:00', 'strokes' => '10,10 200,120']), $eCommunity, $e, []);

		};

		$getTime = fn(string $time) => \util\DateUi::textual($this->days[1].' '.$time, \util\DateUi::TIME_HOUR_MINUTE);

		$this->assertTrue(str_contains($getEmpty($this->days[1].' 09:00:00'), $getTime('13:00:00')), 'le matin commencé, l\'heure de l\'après-midi');
		$this->assertTrue(str_contains($getEmpty($this->days[1].' 13:00:00'), $getTime('08:30:00')), 'l\'après-midi commencé, l\'heure du lendemain');

		$last = $getEmpty($this->days[2].' 08:30:00');

		$this->assertFalse(str_contains($last, $getTime('13:00:00')) or str_contains($last, $getTime('08:30:00')), 'la dernière commencée, plus aucune heure annoncée');
		$this->assertTrue($getEmpty($this->days[1].' 08:00:00') !== $last, 'avant la formation, la page ne dit pas que tout est signé');

		$signed = $getSigned($this->days[2].' 08:30:00');

		$this->assertTrue(strlen($getSigned($this->days[2].' 08:29:00')) > strlen($signed), 'une demi-journée à venir ajoute le rappel du lien');
		$this->assertEquals($signed, $getSigned($this->days[2].' 11:00:00'), 'le témoin : l\'heure seule ne change rien à la page');

	}

	/**
	 * Le mode change d'un geste dans les deux sens tant que personne n'a signé, et se fige à la première
	 * signature. Le passage en électronique donne à chaque personne confirmée son jeton et son code.
	 */
	public function testSwitchLocked(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment1] = $this->createSigningDate();

		$this->assertEquals(Date::ELECTRONIC, $eDate['signing'], 'passée en électronique');
		$this->assertTrue(preg_match('/^[0-9a-f]{30}$/', $eDateEnrollment1['signingToken']) === 1, 'jeton posé au passage');
		$this->assertTrue(preg_match('/^[0-9]{4}$/', $eDateEnrollment1['signingCode']) === 1, 'code de quatre chiffres posé');

		$token = $eDateEnrollment1['signingToken'];

		DateLib::switchSigning($eDate, Date::PAPER);
		$this->assertEquals(Date::PAPER, DateLib::getById($eDate['id'])['signing'], 'revenue au papier');

		DateLib::switchSigning(DateLib::getById($eDate['id']), Date::ELECTRONIC);
		$this->assertEquals($token, $this->getLine($eDateEnrollment1['id'])['signingToken'], 'le jeton déjà posé ne change pas : un e-mail parti reste bon');

		$this->setClock($this->days[1].' 09:00:00');

		$this->assertEquals([], $this->sign($eDateEnrollment1, $this->getKey(1, DateSignature::MORNING)), 'première signature');

		$fw = new \FailWatch();

		DateLib::switchSigning(DateLib::getById($eDate['id']), Date::PAPER);

		$this->assertEquals(['Date::signingLocked'], $this->getFailNames($fw), 'le mode ne change plus après une signature');
		$this->assertEquals(Date::ELECTRONIC, DateLib::getById($eDate['id'])['signing'], 'toujours électronique');

		$eDate = DateLib::getById($eDate['id']);
		DateSignatureLib::fillByDate($eDate, new \Collection());

		$this->assertFalse($eDate->acceptSwitchSigning(), 'la ligne n\'offre plus « Changer »');

	}

	/**
	 * Deux collègues ont la même date ouverte et choisissent le même mode : le second clic le laisse en place, sans rien
	 * réécrire ni journaliser, même après la première signature. Le choix inverse, lui, change encore le mode.
	 */
	public function testSameChoiceTwice(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate] = $this->createSigningDate();

		$switch = fn(string $signing): array => $this->executePage('learning/dateSignature:doSwitch', ['id' => (string)$eDate['id'], 'signing' => $signing]);
		$getState = fn(): array => [
			DateLib::getById($eDate['id'])['signing'],
			DateSigningLog::model()->whereDate($eDate)->whereEvent(DateSigningLog::MODE)->count(),
		];

		$this->assertEquals([Date::ELECTRONIC, 1], $getState(), 'prémisse, passée en électronique une fois');

		$this->assertEquals([\ReloadAction::class, NULL], $switch(Date::PAPER), 'une collègue choisit la feuille papier');
		$this->assertEquals([Date::PAPER, 2], $getState());

		$this->assertEquals([\ReloadAction::class, NULL], $switch(Date::PAPER), 'la seconde aussi, sur sa page restée ouverte');
		$this->assertEquals([Date::PAPER, 2], $getState(), 'la feuille papier reste');

		$this->assertEquals([\ReloadAction::class, NULL], $switch(Date::ELECTRONIC), 'le choix inverse passe');
		$this->assertEquals([\ReloadAction::class, NULL], $switch(Date::ELECTRONIC), 'et se répète sans effet');
		$this->assertEquals([Date::ELECTRONIC, 3], $getState());

		$this->assertEquals([\FailAction::class, 'Date::signing.check'], $this->executePage('learning/dateSignature:doSwitch', ['id' => (string)$eDate['id']]), 'un clic qui ne nomme aucun mode est refusé');
		$this->assertTrue(AlertUi::getError('Date::signing.check', []) !== NULL, 'par une phrase');
		$this->assertEquals([Date::ELECTRONIC, 3], $getState(), 'et rien ne change');

		$eDate = $this->prepareDate($eDate);
		DateSignatureLib::fillByDate($eDate, new \Collection());

		$screen = new DateSignatureUi()->getRecordItem($eDate);
		$this->assertTrue(str_contains($screen, 'post-signing="'.Date::PAPER.'"'), 'le bouton nomme le mode qu\'il annonce, lu : '.$screen);

	}

	/**
	 * Un geste d'émargement envoyé depuis une page ouverte avant celui d'un collègue : la date repassée au papier,
	 * l'émargement clos, la place annulée, la demi-journée déplacée et la première signature se disent par une phrase,
	 * et rien ne s'écrit. Le même geste passe dès que la cause disparaît, et le droit reste une erreur.
	 */
	public function testStalePage(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment1, $eDateEnrollment2] = $this->createSigningDate();

		$this->setClock($this->days[1].' 09:00:00');

		$inputs = [
			'learning/dateSignature:doSendLinks' => ['id' => (string)$eDate['id']],
			'learning/dateSignature:doSendLink' => ['id' => (string)$eDateEnrollment1['id']],
			'learning/dateSignature:doDevice' => ['id' => (string)$eDateEnrollment1['id'], 'slot' => $this->getKey(1, DateSignature::MORNING), 'strokes' => '10,10 200,120', 'reason' => 'Téléphone sans batterie'],
			'learning/dateSignature:doClose' => ['id' => (string)$eDate['id'], 'strokes' => '10,10 200,120'],
		];

		$getState = fn(): array => [
			DateLib::getById($eDate['id'])['signingClosedAt'],
			DateSignature::model()->whereDate($eDate)->count(),
			DateSigningLog::model()->whereDate($eDate)->count(),
		];

		$assertRefused = function(string $page, array $input, string $fail, string $label) use($getState): void {

			$state = $getState();

			$this->assertEquals([\FailAction::class, $fail], $this->executePage($page, $input), $page.' : '.$label);
			$this->assertEquals($state, $getState(), $page.' : '.$label.', rien ne s\'écrit');

		};

		$switch = fn(string $signing): array => $this->executePage('learning/dateSignature:doSwitch', ['id' => (string)$eDate['id'], 'signing' => $signing]);

		$this->assertEquals([\ReloadAction::class, NULL], $switch(Date::PAPER), 'une collègue repasse la date au papier');

		foreach($inputs as $page => $input) {
			$assertRefused($page, $input, 'Date::signingPaper', 'la date est repassée au papier');
		}

		$this->assertTrue(AlertUi::getError('Date::signingPaper', []) !== NULL, 'le refus a son message');

		$this->actAs($this->eUserReader);

		foreach($inputs as $page => $input) {
			$this->assertEquals([\NotAllowedAction::class, NULL], $this->executePage($page, $input), $page.' : hors de l\'encadrement, une erreur de droit');
		}

		$this->actAs($this->eUserAdmin);
		$this->assertEquals([\ReloadAction::class, NULL], $switch(Date::ELECTRONIC), 'elle revient à la signature électronique');

		$assertRefused('learning/dateSignature:doDevice', ['slot' => $this->getKey(5, DateSignature::MORNING)] + $inputs['learning/dateSignature:doDevice'], 'DateSignature::notOpen', 'la demi-journée affichée n\'existe plus');

		$this->setClock($this->days[1].' 08:00:00');
		$assertRefused('learning/dateSignature:doClose', $inputs['learning/dateSignature:doClose'], 'DateSignature::notOpen', 'la première séance n\'a pas commencé');
		$this->setClock($this->days[1].' 09:00:00');

		DateEnrollmentLib::cancel($this->getLine($eDateEnrollment2['id']), DateEnrollment::COMMUNITY);

		foreach(['learning/dateSignature:doSendLink', 'learning/dateSignature:doDevice'] as $page) {
			$assertRefused($page, ['id' => (string)$eDateEnrollment2['id']] + $inputs[$page], 'DateSignature::notConfirmed', 'la place est annulée');
		}

		foreach($inputs as $page => $input) {

			$this->assertEquals([\ReloadAction::class, NULL], $this->executePage($page, $input), $page.' passe quand rien n\'a changé');

			if($page === 'learning/dateSignature:doDevice') {
				$assertRefused('learning/dateSignature:doSwitch', ['id' => (string)$eDate['id'], 'signing' => Date::PAPER], 'Date::signingLocked', 'une personne a signé');
				$this->assertEquals(Date::ELECTRONIC, DateLib::getById($eDate['id'])['signing'], 'le mode reste');
			}

		}

		$this->assertTrue(DateLib::getById($eDate['id'])['signingClosedAt'] !== NULL, 'prémisse, l\'émargement est clos');

		foreach($inputs as $page => $input) {
			$assertRefused($page, $input, 'DateSignature::closed', 'l\'émargement est clos');
		}

		$this->setClock($this->days[4].' 09:00:00');
		$this->assertEquals([\NotExpectedAction::class, NULL], $switch(Date::PAPER), 'le mode d\'une date passée ne se propose plus, et reste une erreur');

	}

	/**
	 * Une demi-journée s'ouvre seule à l'heure de sa séance : avant, la signature est refusée ; pendant,
	 * elle passe à l'heure ; après la fin, c'est un rattrapage à l'heure réelle, jamais antidaté.
	 */
	public function testOpenOnTimeAndLate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eDateEnrollment1, $eDateEnrollment2] = $this->createSigningDate();

		$this->setClock($this->days[1].' 08:29:00');
		$this->assertEquals(['DateSignature::notOpen'], $this->sign($eDateEnrollment1, $this->getKey(1, DateSignature::MORNING)), 'avant 08:30, refusée');

		$this->setClock($this->days[1].' 08:30:00');
		$this->assertEquals([], $this->sign($eDateEnrollment1, $this->getKey(1, DateSignature::MORNING)), 'à 08:30, acceptée');
		$this->assertEquals(['DateSignature::already'], $this->sign($eDateEnrollment1, $this->getKey(1, DateSignature::MORNING)), 'une case ne se signe qu\'une fois');
		$this->assertEquals(['DateSignature::notOpen'], $this->sign($eDateEnrollment1, $this->getKey(1, DateSignature::AFTERNOON)), 'l\'après-midi attend 13:00');
		$this->assertEquals(['DateSignature::notOpen'], $this->sign($eDateEnrollment1, $this->getKey(5, DateSignature::MORNING)), 'une case qui n\'existe pas');

		$this->setClock($this->days[2].' 10:00:00');
		$this->assertEquals([], $this->sign($eDateEnrollment2, $this->getKey(1, DateSignature::MORNING)), 'le lendemain, la case de la veille se rattrape');

		$cDateSignature = DateSignatureLib::getByDate(DateLib::getById($eDateEnrollment1['date']['id']));

		$eDateSignatureOnTime = $cDateSignature->find(fn(DateSignature $e) => $e['dateEnrollment']->is($eDateEnrollment1))->first();
		$eDateSignatureLate = $cDateSignature->find(fn(DateSignature $e) => $e['dateEnrollment']->is($eDateEnrollment2))->first();

		$this->assertFalse($eDateSignatureOnTime['late'], 'signée à l\'heure');
		$this->assertEquals($this->days[1].' 08:30:00', $eDateSignatureOnTime['signedAt'], 'heure de la signature');
		$this->assertTrue($eDateSignatureLate['late'], 'marquée rattrapage');
		$this->assertEquals($this->days[2].' 10:00:00', $eDateSignatureLate['signedAt'], 'le rattrapage garde son heure réelle');

		$cDateSigningLog = DateSigningLogLib::getByDate(DateLib::getById($eDateEnrollment1['date']['id']));
		$eDateSigningLogLate = $cDateSigningLog->find(fn(DateSigningLog $e) => $e['event'] === DateSigningLog::SIGN and $e['dateEnrollment']->is($eDateEnrollment2))->first();

		$this->assertTrue(str_contains($eDateSigningLogLate['details'], '|late|'), 'le journal dit le rattrapage');

	}

	/**
	 * Le jeton désigne sa place et elle seule : un jeton mal formé ne trouve rien, celui d'une place annulée la
	 * trouve sans qu'elle signe, et une signature portée sur une autre date que celle de la place non plus.
	 */
	public function testToken(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment1, $eDateEnrollment2] = $this->createSigningDate();

		$eDateEnrollmentFound = DateEnrollmentLib::getBySigningToken($eDateEnrollment1['signingToken']);

		$this->assertTrue($eDateEnrollmentFound->is($eDateEnrollment1), 'le jeton désigne sa place');
		$this->assertTrue(DateEnrollmentLib::getBySigningToken('zz')->empty(), 'jeton mal formé');
		$this->assertTrue(DateEnrollmentLib::getBySigningToken(str_repeat('0', 30))->empty(), 'un jeton qu\'aucune place ne porte');

		DateEnrollmentLib::cancel($this->getLine($eDateEnrollment2['id']), DateEnrollment::COMMUNITY);

		$eDateEnrollmentCanceled = DateEnrollmentLib::getBySigningToken($eDateEnrollment2['signingToken']);

		$this->assertTrue($eDateEnrollmentCanceled->is($eDateEnrollment2), 'le jeton d\'une place annulée la désigne encore');
		$this->setClock($this->days[1].' 09:00:00');
		$this->assertEquals(['DateSignature::notConfirmed'], $this->sign($eDateEnrollmentCanceled, $this->getKey(1, DateSignature::MORNING)), 'et ne signe plus');
		$this->setClock($this->days[1].' 08:00:00');

		// Une place d'une autre date de la même formation, que l'on présenterait avec la date de la première.
		$eDateOther = $this->createDate(DateLib::getById($eDate['id'])['course'], 3);
		$eDateEnrollmentOther = $this->enrollConfirmed($eDateOther, $this->createPerson());

		$this->setClock($this->days[1].' 09:00:00');

		$eDateEnrollmentForged = $this->getLine($eDateEnrollmentOther['id']);
		$eDateEnrollmentForged['date'] = DateLib::getById($eDate['id']);

		$e = new DateSignature();
		$e->build(DateSignatureLib::getPropertiesCreate(), ['strokes' => '']);

		$fw = new \FailWatch();

		DateSignatureLib::sign($eDateEnrollmentForged, $e, $this->days[1], DateSignature::MORNING, DateSignature::LINK);

		$this->assertEquals(['DateSignature::notConfirmed'], $this->getFailNames($fw), 'la place d\'une autre date ne signe pas cette feuille');
		$this->assertFalse(DateSignatureLib::existsByDate(DateLib::getById($eDate['id'])), 'aucune signature écrite');

	}

	/**
	 * Après le QR code, le nom et le code désignent la personne ; les échecs se comptent et la page se
	 * ferme au dixième, sans rien dire de qui est inscrit.
	 */
	public function testIdentify(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment1, $eDateEnrollment2] = $this->createSigningDate();

		$cDateEnrollment = new \Collection([$eDateEnrollment1, $eDateEnrollment2]);

		\user\ThrottleLib::clear('learning-signing-ip', getIp());

		$eUser = $eDateEnrollment1['user'];
		$code = $eDateEnrollment1['signingCode'];
		$codeWrong = '0000';

		while(in_array($codeWrong, $cDateEnrollment->getColumn('signingCode'), TRUE)) {
			$codeWrong = sprintf('%04d', (int)$codeWrong + 1);
		}

		$fw = new \FailWatch();

		$eDateEnrollmentFound = DateSignatureLib::identify($eDate, '  '.mb_strtoupper($eUser['lastName']).' ', $code);

		$this->assertTrue($fw->ok(), 'le nom seul, en capitales et entouré d\'espaces');
		$this->assertTrue($eDateEnrollmentFound->is($eDateEnrollment1), 'la bonne personne');

		$this->assertTrue(DateSignatureLib::identify($eDate, $eUser['firstName'].' '.$eUser['lastName'], $code)->is($eDateEnrollment1), 'prénom puis nom');

		for($attempt = 1; $attempt <= DateSignatureLib::LIMIT_IDENTIFY_IP; $attempt++) {

			$fw = new \FailWatch();

			$this->assertTrue(DateSignatureLib::identify($eDate, $eUser['lastName'], $codeWrong)->empty(), 'mauvais code, essai '.$attempt);
			$this->assertEquals(['DateSignature::identify'], $this->getFailNames($fw), 'refus sans détail, essai '.$attempt);

		}

		$fw = new \FailWatch();

		$this->assertTrue(DateSignatureLib::identify($eDate, $eUser['lastName'], $code)->empty(), 'même le bon code est refusé une fois le plafond atteint');
		$this->assertEquals(['DateSignature::identifyThrottled'], $this->getFailNames($fw), 'trop d\'essais');

		$cDateSigningLog = DateSigningLogLib::getByDate($eDate);

		$this->assertEquals(2, $cDateSigningLog->find(fn(DateSigningLog $e) => $e['event'] === DateSigningLog::IDENTIFY)->count(), 'deux identifications au journal');
		$this->assertEquals(DateSignatureLib::LIMIT_IDENTIFY_IP, $cDateSigningLog->find(fn(DateSigningLog $e) => $e['event'] === DateSigningLog::IDENTIFY_FAILED)->count(), 'chaque échec au journal');

		\user\ThrottleLib::clear('learning-signing-ip', getIp());

	}

	/**
	 * La date repasse à la feuille papier après l'envoi des liens : le lien et le QR code le disent, et l'envoi
	 * d'une page restée ouverte aussi, sans rien écrire. Revenue à l'électronique, elle se signe de nouveau.
	 */
	public function testRefusalPaper(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment] = $this->createSigningDate();

		$this->setClock($this->days[1].' 09:00:00');

		$this->assertEquals([NULL, NULL], $this->readRefusals($eDate, $eDateEnrollment), 'prémisse, en électronique, le lien et le QR code ouvrent la signature');

		$this->switchSigning($eDate, Date::PAPER);

		$this->assertEquals(['paper', 'paper'], $this->readRefusals($eDate, $eDateEnrollment), 'le lien et le QR code disent la feuille papier');
		$this->assertSendRefused($eDate, $eDateEnrollment, 'DateSignature::signerPaper', 'DateSignature::signerPaper');

		$this->switchSigning($eDate, Date::ELECTRONIC);

		$this->assertSendAccepted($eDate, $eDateEnrollment);

	}

	/**
	 * Le réseau annule la date : le lien et le QR code le disent à la personne qui les suit.
	 */
	public function testRefusalCanceled(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment] = $this->createSigningDate();

		DateLib::cancel(DateLib::getById($eDate['id']));

		$this->assertEquals(['canceled', 'canceled'], $this->readRefusals($eDate, $eDateEnrollment), 'le lien et le QR code disent l\'annulation');
		$this->assertSendRefused($eDate, $eDateEnrollment, 'DateSignature::signerCanceled', 'DateSignature::signerCanceled');

	}

	/**
	 * La place n'est plus confirmée : son lien le dit, sans mener à la page de l'inscription, que le lien de
	 * signature n'ouvre pas. Le QR code, qui ne sait pas encore qui le suit, garde son formulaire.
	 */
	public function testRefusalUnconfirmed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate] = $this->createSigningDate();

		$eDateEnrollment = $this->enrollPublicConfirmed($eDate, 'zztest.signature-annulee@example.org');
		$eDateEnrollmentSigned = $this->enrollPublicConfirmed($eDate, 'zztest.signature-confirmee@example.org');

		DateEnrollmentLib::prepareSigning(new \Collection([$eDateEnrollment, $eDateEnrollmentSigned]));

		DateEnrollmentLib::cancel($this->getLine($eDateEnrollment['id']), DateEnrollment::COMMUNITY);

		$this->setClock($this->days[1].' 09:00:00');

		$this->assertEquals(['unconfirmed', NULL], $this->readRefusals($eDate, $eDateEnrollment), 'le lien le dit, le QR code garde son formulaire');
		$this->assertSendRefused($eDate, $eDateEnrollment, 'DateSignature::signerUnconfirmed', 'DateSignature::identify');

		$this->actAs(new \user\User());
		$page = $this->renderRoute($this->getPath().'/emargement/'.$eDateEnrollment['signingToken']);
		$this->actAs($this->eUserAdmin);

		$this->assertTrue(str_contains($page, encode($eDate['course']['name'])), 'la page nomme la formation');
		$this->assertFalse(str_contains($page, $eDateEnrollment['token']), 'elle ne porte pas l\'adresse de l\'inscription');

		$this->assertSendAccepted($eDate, $eDateEnrollmentSigned);

	}

	/**
	 * Une place annulée après une signature garde la présence que cette signature a écrite, comme la feuille
	 * signée garde la signature. Une présence pointée à la main part avec la place (`DateAttend.t.php`).
	 */
	public function testSignedThenCanceled(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollmentSigned, $eDateEnrollment] = $this->createSigningDate();

		$this->setClock($this->days[1].' 09:00:00');

		$this->assertEquals([], $this->sign($eDateEnrollmentSigned, $this->getKey(1, DateSignature::MORNING)), 'la personne signe');

		$attendedAt = $this->getLine($eDateEnrollmentSigned['id'])['attendedAt'];
		$this->assertTrue($attendedAt !== NULL, 'sa signature la dit présente');

		DateEnrollmentLib::cancel($this->getLine($eDateEnrollmentSigned['id']), DateEnrollment::COMMUNITY);
		DateEnrollmentLib::cancel($this->getLine($eDateEnrollment['id']), DateEnrollment::COMMUNITY);

		$eDateEnrollmentCanceled = $this->getLine($eDateEnrollmentSigned['id']);

		$this->assertEquals([DateEnrollment::CANCELED, $attendedAt], [$eDateEnrollmentCanceled['status'], $eDateEnrollmentCanceled['attendedAt']], 'sa place annulée garde sa présence');
		$this->assertEquals([$eDateEnrollmentSigned['id']], array_values(DateEnrollmentLib::getSheetByDate($eDate)->getIds()), 'la feuille signée la garde, sans l\'autre personne');

	}

	/** Une demi-journée signée retient la place, sans attendre l'appel de l'équipe (décidé le 2026-12-27). */
	public function testSignedKeepsPlace(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eDateEnrollmentSigned, $eDateEnrollment] = $this->createSigningDate();

		$this->setClock($this->days[1].' 09:00:00');

		$acceptCancel = function(DateEnrollment $eDateEnrollmentRead): bool {

			$eDateEnrollmentRead = $this->getLine($eDateEnrollmentRead['id']);
			CommunityLib::fillPaidSale(new \Collection([$eDateEnrollmentRead]));

			return $eDateEnrollmentRead->acceptCancelMine();

		};

		$this->assertEquals([TRUE, TRUE], [$acceptCancel($eDateEnrollmentSigned), $acceptCancel($eDateEnrollment)], 'avant de signer, chacune peut annuler, le jour même');

		$this->assertEquals([], $this->sign($eDateEnrollmentSigned, $this->getKey(1, DateSignature::MORNING)), 'la personne signe');

		$this->assertEquals([FALSE, TRUE], [$acceptCancel($eDateEnrollmentSigned), $acceptCancel($eDateEnrollment)], 'qui a signé n\'annule plus, l\'autre si');

		$fw = new \FailWatch();

		DateEnrollmentLib::cancel($this->getLine($eDateEnrollmentSigned['id']), DateEnrollment::USER);

		$this->assertEquals(['DateEnrollment::changed'], $this->getFailNames($fw), 'le refus est nommé');
		$this->assertEquals(DateEnrollment::CONFIRMED, $this->getLine($eDateEnrollmentSigned['id'])['status'], 'et sa place reste');

	}

	/**
	 * Plusieurs raisons à la fois : la date annulée se dit avant la place qui n'est plus confirmée, et celle-ci
	 * avant la feuille papier ou l'émargement clos, qui ne la concernent plus.
	 */
	public function testRefusalOrder(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment1, $eDateEnrollment2] = $this->createSigningDate();

		$this->setClock($this->days[1].' 09:00:00');

		DateEnrollmentLib::cancel($this->getLine($eDateEnrollment2['id']), DateEnrollment::COMMUNITY);
		$this->switchSigning($eDate, Date::PAPER);

		$this->assertEquals(['unconfirmed', 'paper'], $this->readRefusals($eDate, $eDateEnrollment2), 'place annulée d\'une date sur papier');
		$this->assertEquals(['paper', 'paper'], $this->readRefusals($eDate, $eDateEnrollment1), 'place confirmée de la même date');

		$this->switchSigning($eDate, Date::ELECTRONIC);

		DateSignatureLib::close(DateLib::getById($eDate['id']), $this->buildCounter('10,10 200,120'));

		$this->assertEquals(['unconfirmed', 'closed'], $this->readRefusals($eDate, $eDateEnrollment2), 'place annulée d\'un émargement clos');
		$this->assertEquals(['closed', 'closed'], $this->readRefusals($eDate, $eDateEnrollment1), 'place confirmée du même émargement');
		$this->assertSendRefused($eDate, $eDateEnrollment1, 'DateSignature::closed', 'DateSignature::closed');

		[$eDateCanceled, , $eDateEnrollmentCanceled] = $this->createSigningDate(3, first: FALSE);

		DateEnrollmentLib::cancel($this->getLine($eDateEnrollmentCanceled['id']), DateEnrollment::COMMUNITY);
		$this->switchSigning($eDateCanceled, Date::PAPER);
		DateLib::cancel(DateLib::getById($eDateCanceled['id']));

		$this->assertEquals(['canceled', 'canceled'], $this->readRefusals($eDateCanceled, $eDateEnrollmentCanceled), 'les trois à la fois, l\'annulation de la date');

	}

	/**
	 * Une adresse devinée n'apprend rien : ni un jeton que personne ne porte, ni le numéro d'une date qui n'est
	 * jamais passée à la signature électronique, donc sans QR code affiché, ni ce qu'un autre réseau tient.
	 */
	public function testRefusalUnknown(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment] = $this->createSigningDate();

		$eDateNeverElectronic = $this->createDate($this->getCourse($eDate['course']['id']), 5);
		$eDateNeverElectronicCanceled = $this->createDate($this->getCourse($eDate['course']['id']), 5);

		DateLib::cancel(DateLib::getById($eDateNeverElectronicCanceled['id']));

		$this->switchSigning($eDate, Date::PAPER);

		$pathOther = 'reseau/'.\structure\CommunityLib::getByStructure($this->getCommunity(\structure\FixtureLib::G4))['fqn'];

		$this->assertEquals(['paper', 'paper'], $this->readRefusals($eDate, $eDateEnrollment), 'prémisse, la date repassée au papier se dit');

		$paths = [
			'un jeton que personne ne porte' => $this->getPath().'/emargement/'.str_repeat('0', 30),
			'le jeton lu sous un autre réseau' => $pathOther.'/emargement/'.$eDateEnrollment['signingToken'],
			'la date lue sous un autre réseau' => $pathOther.'/formations/'.$eDate['id'].'/emargement',
			'une date qui n\'est jamais passée en électronique' => $this->getPath().'/formations/'.$eDateNeverElectronic['id'].'/emargement',
			'une date annulée qui n\'y est jamais passée' => $this->getPath().'/formations/'.$eDateNeverElectronicCanceled['id'].'/emargement',
		];

		foreach($paths as $label => $path) {
			$this->assertEquals('introuvable', $this->readRefusal($path), $label);
		}

		LearningSetting::$structuresSigning = [];

		$this->assertEquals(['introuvable', 'introuvable'], $this->readRefusals($eDate, $eDateEnrollment), 'un réseau sans émargement électronique');

	}

	/**
	 * Ce que disent le lien de la personne et le QR code de la date, sans compte : la raison du refus, NULL quand
	 * la page fait signer, `introuvable` pour la page 404.
	 *
	 * @return array{0: ?string, 1: ?string}
	 */
	private function readRefusals(Date $eDate, DateEnrollment $eDateEnrollment): array {

		return [
			$this->readRefusal($this->getPath().'/emargement/'.$eDateEnrollment['signingToken']),
			$this->readRefusal($this->getPath().'/formations/'.$eDate['id'].'/emargement'),
		];

	}

	private function readRefusal(string $path): ?string {

		$this->actAs(new \user\User());

		try {

			$this->assertEquals([\ViewAction::class, NULL], $this->executePage($path, [], 'GET', data: $data), $path.' rend une page');

			if(property_exists($data, 'eDateEnrollment')) {
				return $data->eDateEnrollment->getSigningRefusal();
			}

			if(property_exists($data, 'eDate')) {
				return $data->eDate->getSigningRefusal();
			}

			return 'introuvable';

		} finally {
			$this->actAs($this->eUserAdmin);
		}

	}

	/**
	 * L'envoi des deux pages restées ouvertes, sans compte : la signature par le lien, puis le nom et le code
	 * après le QR code.
	 */
	private function sendPages(Date $eDate, DateEnrollment $eDateEnrollment): array {

		$this->actAs(new \user\User());

		try {

			return [
				$this->executePage($this->getPath().'/emargement/'.$eDateEnrollment['signingToken'].'/:doSign', ['slot' => $this->getKey(1, DateSignature::MORNING), 'strokes' => '10,10 200,120']),
				$this->executePage($this->getPath().'/formations/'.$eDate['id'].'/emargement/:doIdentify', ['name' => $eDateEnrollment->getLastName(), 'code' => $eDateEnrollment['signingCode']]),
			];

		} finally {
			$this->actAs($this->eUserAdmin);
		}

	}

	private function assertSendRefused(Date $eDate, DateEnrollment $eDateEnrollment, string $failSign, string $failIdentify): void {

		$getCount = fn(): int => DateSignature::model()->whereDate($eDate)->count();

		$count = $getCount();

		$this->assertEquals([[\FailAction::class, $failSign], [\FailAction::class, $failIdentify]], $this->sendPages($eDate, $eDateEnrollment), 'la page de signature et celle du QR code restées ouvertes');
		$this->assertEquals($count, $getCount(), 'aucune signature ne s\'écrit');

		foreach([$failSign, $failIdentify] as $fail) {
			$this->assertTrue(is_string(AlertUi::getError($fail, [])), $fail.' a son message');
		}

	}

	private function assertSendAccepted(Date $eDate, DateEnrollment $eDateEnrollment): void {

		$this->assertEquals([[\ViewAction::class, NULL], [\RedirectAction::class, NULL]], $this->sendPages($eDate, $eDateEnrollment), 'le même envoi passe une fois la cause retirée');
		$this->assertEquals(1, DateSignature::model()->whereDate($eDate)->whereDateEnrollment($eDateEnrollment)->count(), 'et la signature s\'écrit');

	}

	private function switchSigning(Date $eDate, string $signing): void {

		$fw = new \FailWatch();

		DateLib::switchSigning(DateLib::getById($eDate['id']), $signing);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('changement de mode refusé : '.json_encode($this->getFails($fw))));

	}

	private function getPath(): string {
		return 'reseau/'.\structure\CommunityLib::getByStructure($this->eStructureNetwork)['fqn'];
	}

	/**
	 * La signature pointe la présence sans nommer qui pointe ; un pointage à la main l'emporte et reste ; la
	 * clôture nomme l'encadrant qui contresigne sur les présences nées des signatures.
	 */
	public function testAttendance(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment1, $eDateEnrollment2] = $this->createSigningDate();

		$this->setClock($this->days[1].' 09:00:00');

		$this->sign($eDateEnrollment1, $this->getKey(1, DateSignature::MORNING));

		$eDateEnrollment1 = $this->getLine($eDateEnrollment1['id']);

		$this->assertEquals($this->days[1].' 09:00:00', $eDateEnrollment1['attendedAt'], 'présence pointée à l\'heure de la signature');
		$this->assertTrue($eDateEnrollment1['attendedBy']->empty(), 'personne ne l\'a encore attestée');
		$this->assertTrue($eDateEnrollment1['attendedMinutes'] !== NULL, 'une demi-journée sur trois : une durée réduite');

		// Le pointage de l'équipe, à la main, nomme qui l'a fait.
		$eDateEnrollment2 = $this->getLine($eDateEnrollment2['id']);
		$eDateEnrollment2['attendedAt'] = \Clock::datetime();
		$eDateEnrollment2['attendedBy'] = $this->eUserAdmin;
		$eDateEnrollment2['attendedMinutes'] = 60;
		DateEnrollmentLib::update($eDateEnrollment2, ['attendedAt', 'attendedBy', 'attendedMinutes']);

		$this->sign($eDateEnrollment2, $this->getKey(1, DateSignature::MORNING));

		$this->assertEquals(60, $this->getLine($eDateEnrollment2['id'])['attendedMinutes'], 'le pointage à la main n\'est pas touché par une signature');

		$this->setClock($this->days[1].' 13:30:00');
		$this->sign($eDateEnrollment1, $this->getKey(1, DateSignature::AFTERNOON));
		$this->setClock($this->days[2].' 09:00:00');
		$this->sign($eDateEnrollment1, $this->getKey(2, DateSignature::MORNING));

		$this->assertEquals(NULL, $this->getLine($eDateEnrollment1['id'])['attendedMinutes'], 'toutes les demi-journées signées : la durée de la date');

		$this->setClock($this->days[2].' 12:30:00');

		DateSignatureLib::close(DateLib::getById($eDate['id']), $this->buildCounter(''));

		$eDateEnrollment1 = $this->getLine($eDateEnrollment1['id']);

		$this->assertTrue($eDateEnrollment1['attendedBy']->is($this->eUserAdmin), 'la clôture nomme l\'encadrant qui contresigne');
		$this->assertEquals($this->days[2].' 12:30:00', $eDateEnrollment1['attendedAt'], 'à l\'heure de la clôture');

	}

	/**
	 * Sur l'appareil de l'encadrement, la signature exige sa raison, et nomme qui tenait l'appareil.
	 */
	public function testDevice(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment1] = $this->createSigningDate();

		$this->setClock($this->days[1].' 09:00:00');

		$e = new DateSignature();

		$fw = new \FailWatch();

		$e->build([...DateSignatureLib::getPropertiesCreate(), 'reason'], ['strokes' => '', 'reason' => '']);

		$this->assertEquals(['DateSignature::reason.empty'], $this->getFailNames($fw), 'sans raison, refusée');

		$e = new DateSignature();

		$fw = new \FailWatch();

		$e->build([...DateSignatureLib::getPropertiesCreate(), 'reason'], ['strokes' => '', 'reason' => 'Téléphone sans batterie']);

		DateSignatureLib::sign($this->getLine($eDateEnrollment1['id']), $e, $this->days[1], DateSignature::MORNING, DateSignature::DEVICE);

		$this->assertTrue($fw->ok(), 'avec sa raison, acceptée');

		$eDateSignature = DateSignatureLib::getByDate($eDate)->first();

		$this->assertTrue($eDateSignature['signedBy']->is($this->eUserAdmin), 'l\'encadrant qui tenait l\'appareil');
		$this->assertEquals('Téléphone sans batterie', $eDateSignature['reason'], 'la raison gardée');

	}

	/**
	 * Le journal ne s'écrit qu'à la suite : ni modification ni effacement d'une ligne seule, et chaque
	 * empreinte reprend la précédente, si bien qu'une ligne changée en base rompt la chaîne.
	 */
	public function testLogAppendOnly(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment1] = $this->createSigningDate();

		$this->setClock($this->days[1].' 09:00:00');
		$this->sign($eDateEnrollment1, $this->getKey(1, DateSignature::MORNING));

		$cDateSigningLog = DateSigningLogLib::getByDate($eDate);

		$this->assertEquals([DateSigningLog::MODE, DateSigningLog::SIGN], $cDateSigningLog->getColumn('event'), 'le passage en électronique, puis la signature');
		$this->assertTrue(DateSigningLogLib::verify($cDateSigningLog), 'la chaîne se vérifie');

		$eDateSigningLog = $cDateSigningLog->last();

		$refused = 0;

		foreach([
			fn() => DateSigningLogLib::update($eDateSigningLog, ['actor']),
			fn() => DateSigningLogLib::delete($eDateSigningLog),
			fn() => DateSignatureLib::update(DateSignatureLib::getByDate($eDate)->first(), ['name']),
			fn() => DateSignatureLib::delete(DateSignatureLib::getByDate($eDate)->first()),
		] as $write) {

			try {
				$write();
			} catch(\Exception) {
				$refused++;
			}

		}

		$this->assertEquals(4, $refused, 'aucune ligne du journal ni signature ne se modifie ni ne s\'efface seule');

		// Une ligne changée en base, hors du produit : en direct, sans `build()`, pour simuler l'altération.
		DateSigningLog::model()->update($eDateSigningLog, ['actor' => 'Autre nom']);

		$this->assertFalse(DateSigningLogLib::verify(DateSigningLogLib::getByDate($eDate)), 'la chaîne rompue se voit');

	}

	/**
	 * La clôture scelle la feuille : son empreinte se reproduit tant que rien ne change, et une signature
	 * altérée en base ne la reproduit plus. Après la clôture, plus aucune signature.
	 */
	public function testSealHash(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment1, $eDateEnrollment2] = $this->createSigningDate();

		$this->setClock($this->days[1].' 09:00:00');
		$this->sign($eDateEnrollment1, $this->getKey(1, DateSignature::MORNING));
		$this->sign($eDateEnrollment2, $this->getKey(1, DateSignature::MORNING), strokes: '');

		$this->setClock($this->days[1].' 12:30:00');

		$fw = new \FailWatch();

		DateSignatureLib::close(DateLib::getById($eDate['id']), $this->buildCounter('5,5 50,50'));

		$this->assertTrue($fw->ok(), 'clôture acceptée');

		$eDate = DateLib::getById($eDate['id']);
		$cDateSignature = DateSignatureLib::getByDate($eDate);

		$this->assertTrue(preg_match('/^[0-9a-f]{64}$/', $eDate['signingHash']) === 1, 'empreinte SHA-256 posée');
		$this->assertEquals($eDate['signingHash'], DateSignatureLib::getSealHash($eDate, $cDateSignature), 'empreinte stable');
		$this->assertTrue(DateSignatureLib::verify($eDate, $cDateSignature), 'la feuille se vérifie');
		$this->assertEquals(3, $cDateSignature->count(), 'deux signatures et la contresignature');
		$this->assertTrue($cDateSignature->find(fn(DateSignature $e) => $e['dateEnrollment']->is($eDateEnrollment2))->first()->isTyped(), 'rien tracé : le nom fait la signature');

		$this->setClock($this->days[1].' 13:30:00');
		$this->assertEquals(['DateSignature::closed'], $this->sign($eDateEnrollment1, $this->getKey(1, DateSignature::AFTERNOON)), 'plus de signature après la clôture');

		// Une signature changée en base, hors du produit : en direct, sans `build()`, pour simuler l'altération.
		DateSignature::model()->update($cDateSignature->first(), ['strokes' => '1,1 2,2']);

		$this->assertFalse(DateSignatureLib::verify($eDate, DateSignatureLib::getByDate($eDate)), 'une signature altérée ne reproduit plus l\'empreinte');

	}

	/**
	 * Six ans après la fin d'une date d'un réseau anonymisé, ses signatures et son journal partent, et le
	 * jeton et le code de chaque place avec l'anonymisation de l'inscription.
	 */
	public function testPurgeAnonymized(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment1] = $this->createSigningDate();

		$this->setClock($this->days[1].' 09:00:00');
		$this->sign($eDateEnrollment1, $this->getKey(1, DateSignature::MORNING));

		$this->assertTrue(DateSignatureLib::existsByDate($eDate), 'une signature écrite');

		LearningSetting::$structuresAnonymized = [$this->eStructureNetwork['id']];

		$this->assertEquals(0, DateSignatureLib::purgeAnonymized(), 'une date récente garde ses signatures');

		$this->setClock(date('Y-m-d', strtotime($this->days[2].' + '.(LearningSetting::ANONYMIZE_YEARS + 1).' years')).' 12:00:00');

		$this->assertTrue(DateSignatureLib::purgeAnonymized() >= 1, 'la date de plus de six ans est purgée');
		$this->assertFalse(DateSignatureLib::existsByDate($eDate), 'ses signatures sont parties');
		$this->assertEquals(0, DateSigningLogLib::getByDate($eDate)->count(), 'son journal aussi');

		DateEnrollmentLib::anonymizeAll();

		$eDateEnrollment1 = $this->getLine($eDateEnrollment1['id']);

		$this->assertEquals(NULL, $eDateEnrollment1['signingToken'], 'jeton retiré à l\'anonymisation');
		$this->assertEquals(NULL, $eDateEnrollment1['signingCode'], 'code retiré à l\'anonymisation');

	}

	/**
	 * Une formation dont une date a un journal d'émargement ne s'efface pas : signatures et journal ne
	 * partent qu'à l'anonymisation.
	 */
	public function testDeleteKeepsSigning(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment1] = $this->createSigningDate();

		$this->setClock($this->days[1].' 09:00:00');
		$this->sign($eDateEnrollment1, $this->getKey(1, DateSignature::MORNING));

		$logs = DateSigningLogLib::getByDate($eDate)->count();

		$fw = new \FailWatch();

		CourseLib::delete(CourseLib::getById($eDate['course']['id']));

		$this->assertEquals(['Course::deleteSigned'], $this->getFailNames($fw), 'la formation reste');
		$this->assertTrue(DateSignatureLib::existsByDate($eDate), 'les signatures restent');
		$this->assertEquals($logs, DateSigningLogLib::getByDate($eDate)->count(), 'le journal reste');

	}

	/**
	 * Un jeton tiré par une autre écriture entre la lecture et l'écriture garde sa place : l'élément reprend
	 * la valeur en base, celle que le courriel enverra.
	 */
	public function testPrepareSigningKeepsStored(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eDateEnrollment1] = $this->createSigningDate();

		$eDateEnrollmentStale = new DateEnrollment([
			'id' => $eDateEnrollment1['id'],
			'signingToken' => NULL,
			'signingCode' => NULL,
		]);

		DateEnrollmentLib::prepareSigning(new \Collection([$eDateEnrollmentStale]));

		$this->assertEquals($eDateEnrollment1['signingToken'], $eDateEnrollmentStale['signingToken'], 'le jeton en base');
		$this->assertEquals($eDateEnrollment1['signingCode'], $eDateEnrollmentStale['signingCode'], 'le code en base');
		$this->assertEquals($eDateEnrollment1['signingToken'], $this->getLine($eDateEnrollment1['id'])['signingToken'], 'rien de réécrit');

	}

	/**
	 * Une date en émargement électronique ne reçoit pas de feuille papier, une date papier si.
	 */
	public function testSheetUploadPaperOnly(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate] = $this->createSigningDate();

		$this->setClock($this->days[3].' 12:00:00');

		$eDate['sheets'] = 0;

		$this->assertFalse($eDate->acceptSheetUpload(), 'électronique, pas de dépôt');

		$eDate['signing'] = Date::PAPER;

		$this->assertTrue($eDate->acceptSheetUpload(), 'papier, le dépôt reste');

	}

	/**
	 * Le journal en CSV : l'en-tête, une ligne par événement dans l'ordre de la chaîne, chaque ligne avec
	 * l'empreinte de la précédente, et une raison qui porte un point-virgule et des guillemets rendue
	 * entière dans sa cellule. Un document remis à un tiers : son contenu se vérifie.
	 */
	public function testJournalCsv(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment1] = $this->createSigningDate();

		$this->setClock($this->days[1].' 09:00:00');

		$reason = 'Batterie; "vide"';

		$e = new DateSignature();

		$fw = new \FailWatch();

		$e->build([...DateSignatureLib::getPropertiesCreate(), 'reason'], ['strokes' => '', 'reason' => $reason]);

		DateSignatureLib::sign($this->getLine($eDateEnrollment1['id']), $e, $this->days[1], DateSignature::MORNING, DateSignature::DEVICE);

		$this->assertTrue($fw->ok(), 'signature sur l\'appareil');

		$cDateSigningLog = DateSigningLogLib::getByDate($eDate);
		$lines = new DateSigningLogUi()->getExport($cDateSigningLog, DateEnrollmentLib::getSheetByDate($eDate));

		$this->assertEquals(13, count($lines[0]), 'treize colonnes');
		$this->assertEquals($cDateSigningLog->count() + 1, count($lines), 'une ligne par événement, après l\'en-tête');

		$hashes = $cDateSigningLog->getColumn('hash');

		$this->assertEquals('', $lines[1][12], 'la première ligne n\'a pas de précédente');
		$this->assertEquals($hashes[0], $lines[2][12], 'chaque ligne cite la précédente');
		$this->assertEquals($hashes[count($hashes) - 1], $lines[count($lines) - 1][11], 'la dernière empreinte');

		$lineSign = $lines[count($lines) - 1];

		$this->assertEquals($reason, $lineSign[7], 'la raison entière');
		$this->assertEquals($eDateEnrollment1->getSignerName(), $lineSign[3], 'la personne nommée');

		$csv = \util\CsvLib::toCsv($lines);
		$rows = array_map(fn(string $row) => str_getcsv($row, ';', '"', ''), array_values(array_filter(explode("\n", $csv), fn(string $row) => $row !== '')));

		$this->assertEquals(count($lines), count($rows), 'autant de lignes dans le fichier');
		$this->assertEquals($reason, $rows[count($rows) - 1][7], 'le point-virgule et les guillemets échappés');

	}

}
?>
