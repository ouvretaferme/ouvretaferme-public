<?php
namespace trial;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Une ferme qui répond « Ne pas participer », et qui change d'avis : qui peut refuser et quand, une ligne qui n'est jamais
 * commencée et refusée à la fois, les comptes et les listes de l'équipe, les cinq chemins d'une invitation ou d'une relance,
 * la saisie que l'équipe ne fait pas à sa place, et ce qu'elle lit une fois l'essai clôturé. Joué par les routes, dans la
 * base partagée que la transaction annule. Chaque refus a son témoin : l'autre participant du même essai.
 *
 * Deux réponses au même instant se jouent sur deux connexions. La seconde ne voit que des lignes validées : l'essai de
 * ces cas s'écrit pour de bon, sous un nom à lui, et se retire à la fin de chacun.
 *
 * Lancement : dev/test package=trial file=Decline
 */
class DeclineTest extends ResultsDecorTest {

	use \structure\PageReplayFixture;

	/** Ce qui reconnait l'essai validé en base, y compris celui qu'un lancement tué aurait laissé. */
	const SIMULTANEOUS = 'Essai du test de deux réponses simultanées';

	public function init(): void {

		parent::init();

		$this->clean();

	}

	public function tearDown(): void {

		try {
			parent::tearDown();
		} finally {
			$this->clean();
		}

	}

	// Hors du Lib, qui ne supprime pas un essai lancé
	private function clean(): void {

		$cTrial = Trial::model()
			->select('id')
			->whereName(self::SIMULTANEOUS)
			->getCollection();

		if($cTrial->empty()) {
			return;
		}

		Participant::model()->whereTrial('IN', $cTrial)->delete();
		Trial::model()->whereId('IN', $cTrial)->delete();

	}

	/**
	 * Un essai en cours et sa seule ferme invitée, validés en base. Écrits sans build() : aucun formulaire ne pose ces états,
	 * et le montage par les Lib validerait aussi les adhésions du décor. L'invitation est datée, aucune tâche ne l'enverra.
	 */
	private function createValidated(): Participant {

		$eParticipant = $this->outsideTestTransaction(function(): Participant {

			$eTrial = new Trial([
				'community' => new \structure\Structure(['id' => \structure\FixtureLib::G3]),
				'plant' => $this->ePlantTomato,
				'name' => self::SIMULTANEOUS,
				'season' => \Clock::year(),
				'public' => FALSE,
				'status' => Trial::OPEN,
				'participantNumber' => 1,
			]);

			Trial::model()->insert($eTrial);

			$eParticipant = new Participant([
				'trial' => $eTrial,
				'user' => $this->eUserMember,
				'number' => 1,
				'invitedAt' => \Clock::datetime(),
			]);

			Participant::model()->insert($eParticipant);

			return $eParticipant;

		});

		// Le décor allume les essais du groupe dans la transaction que le geste précédent a annulée
		\structure\FeatureLib::updateFeature($eParticipant['trial']['community'], 'hasCommunityTrial', TRUE);

		return $eParticipant;

	}

	/**
	 * La réponse `$property` validée par une seconde connexion, après que la transaction du test a lu la ligne sans elle.
	 * Rend cette lecture, celle dont part l'autre réponse.
	 */
	private function answerElsewhere(Participant $eParticipant, string $property): Participant {

		$eParticipantRead = $this->getParticipant($eParticipant['trial'], $eParticipant['user']);
		$this->assertEquals([NULL, NULL], [$eParticipantRead['startedAt'], $eParticipantRead['declinedAt']], 'invitée, elle n\'a rien répondu');
		$this->assertEquals([TRUE, TRUE], [$eParticipantRead->acceptStart(), $eParticipantRead->acceptDecline()], 'et sa page lui propose les deux réponses');

		$database = new \Database('trial');
		$database->exec('SET SESSION innodb_lock_wait_timeout = 1');

		// Hors du Lib, qui écrirait sur la connexion du test
		$written = $database->exec('UPDATE `'.Participant::model()->getDatabase().'`.`'.Participant::model()->getTable().'` SET '.$property.' = '.$database->quote(\Clock::datetime()).' WHERE id = '.(int)$eParticipant['id']);
		$this->assertEquals(1, $written, 'l\'autre réponse est validée');

		$this->assertEquals(['started' => FALSE, 'declined' => FALSE], $this->getState($eParticipant['trial'], $eParticipant['user']), 'et la transaction du test ne la voit pas');

		return $eParticipantRead;

	}

	/** Les deux dates telles que la ligne les porte, réponse de l'autre connexion comprise. */
	private function getStateLocked(Participant $eParticipant): array {

		$eParticipantLocked = ParticipantLib::getForUpdate($eParticipant);

		return ['started' => $eParticipantLocked['startedAt'] !== NULL, 'declined' => $eParticipantLocked['declinedAt'] !== NULL];

	}

	private function decline(Trial $eTrial, \user\User $eUser): void {

		$fw = new \FailWatch();
		ParticipantLib::decline($this->getParticipant($eTrial, $eUser));
		$this->assertTrue($fw->ok(), 'refus enregistré, lu : '.json_encode($fw->get()));

	}

	/** Le geste de `$eUser` sur la participation de `$eUserParticipant`, comme le navigateur l'envoie. */
	private function post(string $gesture, Trial $eTrial, \user\User $eUserParticipant, \user\User $eUser): \Throwable {
		return $this->replayPage('trial/participant:'.$gesture, NULL, 'POST', $eUser, ['id' => $this->getParticipant($eTrial, $eUserParticipant)['id']]);
	}

	/** L'onglet qu'ouvre l'adresse, ou la classe du refus. */
	private function open(string $url, \user\User $eUser, \stdClass $data = new \stdClass()): string {

		$action = $this->replayPage($url, NULL, 'GET', $eUser, [], data: $data);

		return ($action instanceof \CommunityAction) ? $data->tab : get_class($action);

	}

	/** Ce que l'onglet « Ma saisie » propose à `$eUser`. */
	private function readMine(Trial $eTrial, \user\User $eUser): string {

		$data = new \stdClass();
		$this->assertEquals('entry', $this->open(ParticipantUi::urlEntry($eTrial), $eUser, $data), 'l\'onglet « Ma saisie » s\'ouvre');

		return new ParticipantUi()->getMine($data->eTrial, $data->eParticipant, $data->cVariety, $data->cCriterion);

	}

	/** Les deux dates de la ligne, l'une ou l'autre posée. */
	private function getState(Trial $eTrial, \user\User $eUser): array {

		$eParticipant = $this->getParticipant($eTrial, $eUser);

		return ['started' => $eParticipant['startedAt'] !== NULL, 'declined' => $eParticipant['declinedAt'] !== NULL];

	}

	private function assertRefused(\Throwable $action, string $fail, string $case): void {
		$this->assertTrue($action instanceof \FailAction and $action->getFailWatch()->has($fail), $case.', lu : '.$this->describeThrown($action));
	}

	/** Refuser, puis changer d'avis : les deux boutons du départ, celui qui reste après le refus, et la saisie qui s'ouvre. */
	public function testDeclineThenChangeOfMind(): void {

		$eTrial = $this->createOpenTrial();
		$doStart = 'data-ajax="/trial/participant:doStart"';
		$doDecline = 'data-ajax="/trial/participant:doDecline"';

		$html = $this->readMine($eTrial, $this->eUserMember);
		$this->assertEquals([TRUE, TRUE], [str_contains($html, $doStart), str_contains($html, $doDecline)], 'invitée, elle a les deux réponses');

		$action = $this->post('doDecline', $eTrial, $this->eUserMember, $this->eUserMember);
		$this->assertTrue($action instanceof \ReloadAction, 'le refus recharge la page, lu : '.$this->describeThrown($action));
		$this->assertEquals(['started' => FALSE, 'declined' => TRUE], $this->getState($eTrial, $this->eUserMember), 'le refus est daté');
		$this->assertEquals(['started' => FALSE, 'declined' => FALSE], $this->getState($eTrial, $this->eUserStaff), 'l\'autre participant ne bouge pas');

		$html = $this->readMine($eTrial, $this->eUserMember);
		$this->assertEquals([TRUE, FALSE], [str_contains($html, $doStart), str_contains($html, $doDecline)], 'après le refus, elle peut encore commencer');
		$this->assertTrue(str_contains($html, s("Vous ne participez pas à cet essai")), 'et l\'onglet le dit');
		$this->assertEquals('entry', $this->open(TrialUi::url($eTrial), $this->eUserMember), 'l\'essai s\'ouvre encore sur sa réponse');

		$action = $this->post('doStart', $eTrial, $this->eUserMember, $this->eUserMember);
		$this->assertTrue($action instanceof \ReloadAction, 'elle change d\'avis, lu : '.$this->describeThrown($action));
		$this->assertEquals(['started' => TRUE, 'declined' => FALSE], $this->getState($eTrial, $this->eUserMember), 'le refus s\'efface avec la saisie commencée');

	}

	/** « Quitter l'essai » efface la ligne : ce geste ne se propose qu'à qui a commencé, « Ne pas participer » étant celui des autres. */
	public function testLeavingIsForStartedEntries(): void {

		$eTrial = $this->createOpenTrial();

		$read = function() use($eTrial): bool {
			$this->setUser($this->eUserMember);
			$items = new ParticipantUi()->getEntryItems($this->getParticipant($eTrial, $this->eUserMember));
			$this->setUser($this->eUserStaff);
			return str_contains($items, '/trial/participant:doDelete');
		};

		$this->assertFalse($read(), 'invitée');
		$this->decline($eTrial, $this->eUserMember);
		$this->assertFalse($read(), 'après un refus');
		ParticipantLib::start($this->getParticipant($eTrial, $this->eUserMember));
		$this->assertTrue($read(), 'saisie commencée');

	}

	/** « Quitter l'essai » efface la saisie : un trait le sépare du geste qui le précède, et rien ne le précède sans autre geste. */
	public function testLeavingStandsApart(): void {

		$eTrial = $this->createOpenTrial();
		ParticipantLib::start($this->getParticipant($eTrial, $this->eUserMember));

		$count = function(Trial $eTrial): array {
			$this->setUser($this->eUserMember);
			$items = new ParticipantUi()->getEntryItems($this->getParticipant($eTrial, $this->eUserMember));
			$this->setUser($this->eUserStaff);
			return [substr_count($items, 'dropdown-item'), substr_count($items, 'dropdown-divider')];
		};

		$this->assertEquals([2, 1], $count($eTrial), 'masquer son nom, puis quitter');

		// Sans `build()` : l'anonymat se fixe avant le démarrage, le décor le pose sur l'essai déjà ouvert
		Trial::model()->update($eTrial, ['anonymous' => TRUE]);
		$this->assertEquals([1, 0], $count($eTrial), 'un essai anonyme ne propose que de quitter');

	}

	/** Deux onglets ouverts avant la réponse : la ligne ne porte jamais les deux dates, quel que soit l'ordre des gestes. */
	public function testNeverStartedAndDeclined(): void {

		$eTrial = $this->createOpenTrial();

		// Les deux gestes partent de la ligne telle que chaque onglet l'a lue, avant l'autre.
		$eParticipantRead = $this->getParticipant($eTrial, $this->eUserMember);
		ParticipantLib::start($this->getParticipant($eTrial, $this->eUserMember));

		$fw = new \FailWatch();
		ParticipantLib::decline($eParticipantRead);
		$this->assertTrue($fw->has('Participant::decline.changed'), 'commencée ailleurs, elle ne se refuse plus');
		$this->assertEquals(['started' => TRUE, 'declined' => FALSE], $this->getState($eTrial, $this->eUserMember), 'commencer puis refuser');

		$eParticipantRead = $this->getParticipant($eTrial, $this->eUserStaff);
		$this->decline($eTrial, $this->eUserStaff);

		$fw = new \FailWatch();
		ParticipantLib::start($eParticipantRead);
		$this->assertTrue($fw->ok(), 'refusée ailleurs, elle se commence, lu : '.json_encode($fw->get()));
		$this->assertEquals(['started' => TRUE, 'declined' => FALSE], $this->getState($eTrial, $this->eUserStaff), 'refuser puis commencer');

		$this->assertRefused($this->post('doDecline', $eTrial, $this->eUserStaff, $this->eUserStaff), 'Participant::decline.changed', 'le bouton d\'une page restée ouverte est refusé, avec sa raison');
		$this->assertRefused($this->post('doStart', $eTrial, $this->eUserStaff, $this->eUserStaff), 'Participant::start.changed', 'une saisie ne se commence pas deux fois');

	}

	/** « Commencer » validé pendant que « Ne pas participer » s'exécute : le refus le voit et ne s'écrit pas. */
	public function testStartedWhileDeclining(): void {

		$eParticipant = $this->createValidated();
		$eParticipantRead = $this->answerElsewhere($eParticipant, 'startedAt');

		$fw = new \FailWatch();
		ParticipantLib::decline($eParticipantRead);

		$this->assertTrue($fw->has('Participant::decline.changed'), 'le refus est écarté, lu : '.json_encode($fw->get()));
		$this->assertEquals(['started' => TRUE, 'declined' => FALSE], $this->getStateLocked($eParticipant), 'la saisie reste commencée');

	}

	/** « Ne pas participer » validé pendant que « Commencer » s'exécute : la saisie commence, et le refus s'efface. */
	public function testDeclinedWhileStarting(): void {

		$eParticipant = $this->createValidated();
		$eParticipantRead = $this->answerElsewhere($eParticipant, 'declinedAt');

		$fw = new \FailWatch();
		ParticipantLib::start($eParticipantRead);

		$this->assertTrue($fw->ok(), 'la saisie commence, lu : '.json_encode($fw->get()));
		$this->assertEquals(['started' => TRUE, 'declined' => FALSE], $this->getStateLocked($eParticipant), 'le refus est effacé');

	}

	public function testGesturesOutOfOrder(): void {

		$eTrial = $this->createOpenTrial();

		$this->assertRefused($this->post('doFinish', $eTrial, $this->eUserMember, $this->eUserMember), 'Participant::finish.changed', 'une saisie jamais commencée ne se termine pas');

		$this->decline($eTrial, $this->eUserMember);
		$this->assertRefused($this->post('doFinish', $eTrial, $this->eUserMember, $this->eUserMember), 'Participant::finish.changed', 'ni après un refus');
		$this->assertRefused($this->post('doDecline', $eTrial, $this->eUserMember, $this->eUserMember), 'Participant::decline.changed', 'un refus ne se répète pas');
		$this->assertTrue($this->getParticipant($eTrial, $this->eUserMember)['finishedAt'] === NULL, 'rien n\'est terminé');

	}

	/** Seule la ferme répond pour elle : ni l'équipe, ni un autre participant, ni un autre groupe. */
	public function testOnlyTheParticipantDeclines(): void {

		$eTrial = $this->createOpenTrial();

		foreach([
			[$this->eUserMember, $this->eUserStaff, 'l\'équipe'],
			[$this->eUserStaff, $this->eUserMember, 'un autre participant'],
			[$this->eUserMember, $this->eUserOther, 'l\'équipe d\'un autre groupe'],
			[$this->eUserMember, $this->eUserOutside, 'un compte sans adhésion'],
		] as [$eUserParticipant, $eUser, $who]) {

			$action = $this->post('doDecline', $eTrial, $eUserParticipant, $eUser);
			$this->assertTrue($action instanceof \NotAllowedAction, $who.' ne refuse pas à sa place, lu : '.$this->describeThrown($action));
			$this->assertFalse($this->getState($eTrial, $eUserParticipant)['declined'], $who.' n\'écrit rien');

		}

		$this->post('doDecline', $eTrial, $this->eUserMember, $this->eUserMember);
		$this->assertTrue($this->getState($eTrial, $this->eUserMember)['declined'], 'le témoin : elle-même refuse');

	}

	/** L'essai se clôture entre l'ouverture de la page et le geste : ni commencer, ni refuser ne s'écrit après la clôture. */
	public function testNothingAfterTheClosing(): void {

		$eTrial = $this->createOpenTrial();

		$eParticipantMember = $this->getParticipant($eTrial, $this->eUserMember);
		$eParticipantStaff = $this->getParticipant($eTrial, $this->eUserStaff);

		$this->close($eTrial);

		$fw = new \FailWatch();
		ParticipantLib::start($eParticipantMember);
		$this->assertTrue($fw->has('Participant::start.changed'), 'commencer pendant la clôture est refusé');

		$fw = new \FailWatch();
		ParticipantLib::decline($eParticipantStaff);
		$this->assertTrue($fw->has('Participant::decline.changed'), 'refuser aussi');

		foreach([$this->eUserMember, $this->eUserStaff] as $eUser) {
			$this->assertEquals(['started' => FALSE, 'declined' => FALSE], $this->getState($eTrial, $eUser), 'rien n\'est écrit');
		}

		$this->assertEquals('varieties', $this->open(TrialUi::url($eTrial), $this->eUserMember), 'et les résultats restent fermés à qui n\'avait pas commencé');

	}

	/** Le témoin du cas précédent : commencer juste avant la clôture ouvre les résultats. */
	public function testStartedJustBeforeTheClosing(): void {

		$eTrial = $this->createOpenTrial();

		ParticipantLib::start($this->getParticipant($eTrial, $this->eUserMember));
		$this->close($eTrial);

		$this->assertEquals('results', $this->open(TrialUi::url($eTrial), $this->eUserMember));

	}

	/** Le refus tient quand l'essai se clôture puis se rouvre, et la ferme peut alors changer d'avis. */
	public function testReopened(): void {

		$eTrial = $this->createOpenTrial();
		$this->decline($eTrial, $this->eUserMember);
		$this->close($eTrial);

		$this->assertRefused($this->post('doStart', $eTrial, $this->eUserMember, $this->eUserMember), 'Participant::start.changed', 'clôturé, elle ne change plus d\'avis');
		$this->assertFalse(str_contains($this->readMine($eTrial, $this->eUserMember), 'data-ajax='), 'et aucun bouton ne le propose');

		TrialLib::reopen(TrialLib::getById($eTrial['id']));

		$this->assertEquals(['started' => FALSE, 'declined' => TRUE], $this->getState($eTrial, $this->eUserMember), 'rouvert, le refus tient');
		$this->assertTrue(str_contains($this->readMine($eTrial, $this->eUserMember), 'data-ajax="/trial/participant:doStart"'), 'et elle peut changer d\'avis');

		$this->post('doStart', $eTrial, $this->eUserMember, $this->eUserMember);
		$this->assertEquals(['started' => TRUE, 'declined' => FALSE], $this->getState($eTrial, $this->eUserMember), 'elle commence');

	}

	/**
	 * Hors de tous les comptes, et encore dans la liste de l'équipe, à la fin : la ferme qui refuse porte ici le premier numéro.
	 */
	public function testCountsAndList(): void {

		$eTrial = $this->createOpenTrial();

		$counts = fn(): array => [
			TrialLib::getById($eTrial['id'])['participants'],
			ParticipantLib::countUnfinished($eTrial),
			ParticipantLib::getPendingByCommunity($this->eStructureA, $this->eUserMember)->count(),
		];

		$this->assertEquals([2, 2, 1], $counts(), 'avant le refus');
		$this->decline($eTrial, $this->eUserMember);
		$this->assertEquals([1, 1, 0], $counts(), 'l\'essai, ce que la clôture attend, et ce que son accueil lui demande');
		$this->assertEquals(1, ParticipantLib::getPendingByCommunity($this->eStructureA, $this->eUserStaff)->count(), 'l\'autre a encore le sien à remplir');

		$getLabel = fn(): string => ParticipantUi::getEntryLabel(ParticipantLib::getPendingByCommunity($this->eStructureA, $this->eUserStaff)->first());
		$this->assertEquals('Commencer ma saisie', $getLabel(), 'qu\'il n\'a pas commencé');

		$data = new \stdClass();
		$this->assertEquals('participants', $this->open(TrialUi::url($eTrial, 'participants'), $this->eUserStaff, $data));
		$this->assertEquals(
			[$this->eUserStaff['id'], $this->eUserMember['id']],
			array_values($data->cParticipant->makeArray(fn(Participant $eParticipant) => $eParticipant['user']['id'])),
			'la liste garde les deux, celle qui ne participe pas en dernier'
		);

	}

	/** L'équipe ne saisit pas à sa place : la page, les valeurs, les photos et la variété non cultivée sont fermées. */
	public function testTeamDoesNotEnterInstead(): void {

		$eTrial = $this->createOpenTrial([
			[['type' => Criterion::NUMBER, 'name' => 'Poids moyen', 'unit' => 'g', 'hasPhotos' => 1], []],
		]);

		$eVariety = $this->getVariety($eTrial, 'Variété A');
		$eCriterion = $this->getCriterion($eTrial, 'Poids moyen');
		$cCriterion = new \Collection([$eCriterion['id'] => $eCriterion]);

		$write = function(\user\User $eUser) use($eTrial, $eVariety, $eCriterion, $cCriterion): array {

			$eParticipant = $this->getParticipant($eTrial, $eUser);
			$written = [$this->open(ParticipantUi::urlCorrect($eParticipant), $this->eUserStaff)];

			$written[] = $this->save($eParticipant, $eVariety, $cCriterion, ['number' => [Value::getIndex($eVariety, $eCriterion) => '12']], corrected: TRUE)->ok();

			$fw = new \FailWatch();
			$ePhoto = new Photo(['participant' => $eParticipant, 'variety' => $eVariety, 'criterion' => $eCriterion]);
			$ePhoto->build(PhotoLib::getPropertiesCreate(), ['hash' => $this->createMedia(), 'takenAt' => \Clock::date()], new \PropertyList('create'));
			PhotoLib::create($ePhoto, corrected: TRUE);
			$written[] = $fw->ok();

			$fw = new \FailWatch();
			ParticipantVarietyLib::updateNotGrown($eParticipant, $this->getVariety($eTrial, 'Variété B'), TRUE, corrected: TRUE);
			$written[] = $fw->ok();

			return $written;

		};

		$this->decline($eTrial, $this->eUserMember);

		$this->assertEquals([\NotExpectedAction::class, FALSE, FALSE, FALSE], $write($this->eUserMember), 'la ferme qui ne participe pas');
		$this->assertEquals([0, 0, 0], array_map(
			fn(\ModuleModel $model) => $model->whereParticipant($this->getParticipant($eTrial, $this->eUserMember))->count(),
			[new ValueModel(), new PhotoModel(), new ParticipantVarietyModel()]
		), 'rien ne s\'écrit');

		$this->assertEquals(['correction', TRUE, TRUE, TRUE], $write($this->eUserStaff), 'le témoin : une autre se corrige');

	}

	/** Ce que l'équipe avait saisi avant le refus sort des résultats sans se perdre : changer d'avis le rend. */
	public function testValuesWaitForAChangeOfMind(): void {

		$eTrial = $this->createOpenTrial();
		$eVariety = $this->getVariety($eTrial, 'Variété A');
		$eCriterion = $this->getOverall($eTrial);

		$input = fn(int $rating): array => ['rating' => [Value::getIndex($eVariety, $eCriterion) => $rating]];
		$cCriterion = new \Collection([$eCriterion['id'] => $eCriterion]);

		$this->assertTrue($this->save($this->getParticipant($eTrial, $this->eUserMember), $eVariety, $cCriterion, $input(5), corrected: TRUE)->ok());
		$this->assertTrue($this->save($this->getParticipant($eTrial, $this->eUserStaff), $eVariety, $cCriterion, $input(1), corrected: TRUE)->ok());

		$read = function() use($eTrial, $eVariety, $eCriterion): array {
			$result = SynthesisLib::getByTrial(TrialLib::getById($eTrial['id']))[1][$eCriterion['id']]['results'][$eVariety['id']];
			return [$result['answered'], $result['value']];
		};

		$this->assertEquals([2, 3], $read(), 'avant le refus, la moyenne de 5 et de 1');

		$this->decline($eTrial, $this->eUserMember);
		$this->assertEquals([1, 1], $read(), 'après, la seule note de l\'autre');
		$this->assertEquals(5, $this->getValue($this->getParticipant($eTrial, $this->eUserMember), $eVariety, $eCriterion)['rating'], 'la sienne est gardée');

		ParticipantLib::start($this->getParticipant($eTrial, $this->eUserMember));
		$this->assertEquals([2, 3], $read(), 'elle change d\'avis, sa note revient');

	}

	/** Le panneau de l'équipe ne propose pas de relancer qui a refusé. */
	public function testReminderPanel(): void {

		$eTrial = $this->createOpenTrial();
		$this->decline($eTrial, $this->eUserMember);

		$data = new \stdClass();
		$action = $this->replayPage('trial/trial:remind', NULL, 'GET', $this->eUserStaff, ['id' => $eTrial['id']], data: $data);

		$this->assertTrue($action instanceof \ViewAction, 'le panneau s\'ouvre, lu : '.$this->describeThrown($action));
		$this->assertEquals([$this->getParticipant($eTrial, $this->eUserStaff)['id']], $data->cParticipant->getIds(), 'l\'autre participant seul');

	}

	/** Un envoi à la main qui nomme la ferme qui a refusé ne la relance pas. */
	public function testReminderPosted(): void {

		$this->setClock('2026-06-10 09:00:00');

		$eTrial = $this->createOpenTrial();
		$this->decline($eTrial, $this->eUserMember);

		$eParticipantMember = $this->getParticipant($eTrial, $this->eUserMember);
		$eParticipantStaff = $this->getParticipant($eTrial, $this->eUserStaff);

		$post = fn(array $participants): \Throwable => $this->replayPage('trial/trial:doRemind', NULL, 'POST', $this->eUserStaff, [
			'id' => $eTrial['id'],
			'reminderSubject' => 'Objet',
			'reminderMessage' => 'Message',
			'reminderParticipants' => $participants,
		]);

		$this->assertRefused($post([$eParticipantMember['id']]), 'Trial::reminderParticipants.check', 'nommée seule');

		$action = $post([$eParticipantMember['id'], $eParticipantStaff['id']]);
		$this->assertTrue($action instanceof \ReloadAction, 'nommée avec une autre, l\'envoi part, lu : '.$this->describeThrown($action));

		$this->assertEquals([NULL, '2026-06-10 09:00:00'], [
			$this->getParticipant($eTrial, $this->eUserMember)['remindedAt'],
			$this->getParticipant($eTrial, $this->eUserStaff)['remindedAt'],
		], 'l\'autre seule est relancée');

	}

	/** La tâche du matin. L'horloge est posée loin devant : la passe balaie tous les essais, et ne doit y trouver que celui-ci. */
	public function testReminderOfTheMorning(): void {

		$this->setClock('2036-06-01 10:00:00');

		$eTrial = $this->createOpenTrial();

		$fw = new \FailWatch();
		$eTrial->build(['reminder', 'deadline', 'reminderDays'], ['reminder' => 1, 'deadline' => '2036-06-20', 'reminderDays' => 7]);
		$this->assertTrue($fw->ok(), 'la relance est réglée, lu : '.json_encode($fw->get()));
		TrialLib::update($eTrial, ['reminder', 'deadline', 'reminderDays']);

		$this->decline($eTrial, $this->eUserMember);

		$this->setClock('2036-06-13 07:45:00');

		if($this->assertEquals([$eTrial['id']], array_values(TrialLib::getToRemind()->getIds()), 'seul l\'essai du test se relance ce jour-là') === FALSE) {
			return;
		}

		TrialLib::remindAll();

		$this->assertEquals([NULL, '2036-06-13 07:45:00'], [
			$this->getParticipant($eTrial, $this->eUserMember)['remindedAt'],
			$this->getParticipant($eTrial, $this->eUserStaff)['remindedAt'],
		], 'l\'autre seule est relancée');

	}

	/** Une ferme refuse pendant qu'une passe envoie : lue avant son refus, elle ne reçoit ni relance ni invitation. */
	public function testDeclinedDuringTheSending(): void {

		$this->setClock('2026-06-10 09:00:00');

		$eTrial = $this->createOpenTrial();

		$cParticipantRemind = ParticipantLib::getToRemind($eTrial);
		$cParticipantInvite = ParticipantLib::getToInvite()->find(fn(Participant $e) => $e['trial']->is($eTrial));
		$this->assertEquals([2, 2], [$cParticipantRemind->count(), $cParticipantInvite->count()], 'les deux attendent leur invitation et leur relance');

		$this->decline($eTrial, $this->eUserMember);

		$send = function(\Collection $cParticipant, \Closure $send): array {

			$sent = [];

			foreach($cParticipant as $eParticipant) {
				$sent[$eParticipant['user']['id']] = $send($eParticipant);
			}

			return [$sent[$this->eUserMember['id']], $sent[$this->eUserStaff['id']]];

		};

		$this->assertEquals([FALSE, TRUE], $send($cParticipantRemind, ParticipantLib::remind(...)), 'la relance');
		$this->assertEquals([FALSE, TRUE], $send($cParticipantInvite, ParticipantLib::invite(...)), 'l\'invitation');

		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);
		$this->assertEquals([NULL, NULL], [$eParticipant['invitedAt'], $eParticipant['remindedAt']], 'aucune des deux n\'est datée');

	}

	/** Une ferme qui a refusé avant que son invitation parte ne la reçoit pas. */
	public function testInvitationNotSentYet(): void {

		$eTrial = $this->createOpenTrial();
		$this->decline($eTrial, $this->eUserMember);

		$cParticipant = ParticipantLib::getToInvite()->find(fn(Participant $e) => $e['trial']->is($eTrial));

		$this->assertEquals([$this->eUserStaff['id']], array_values($cParticipant->makeArray(fn(Participant $e) => $e['user']['id'])), 'l\'autre participant seul');

	}

	/** Le panneau d'invitation la montre sans la proposer, et un envoi à la main qui la nomme est refusé. */
	public function testInvitationPanel(): void {

		$eTrial = $this->createOpenTrial();
		$this->decline($eTrial, $this->eUserMember);

		$data = new \stdClass();
		$action = $this->replayPage('trial/participant:create', NULL, 'GET', $this->eUserStaff, ['trial' => $eTrial['id']], data: $data);
		$this->assertTrue($action instanceof \ViewAction, 'le panneau s\'ouvre, lu : '.$this->describeThrown($action));

		$this->setUser($this->eUserStaff);
		$panel = new ParticipantUi()->create($data->eTrial, $data->cUserCandidate, $data->cParticipant, $data->ccStructure);
		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$panel->body.'</body></html>', LIBXML_NOERROR);

		$read = function(\user\User $eUser) use($document): array {
			$checkbox = $document->querySelector('input[type="checkbox"][value="'.$eUser['id'].'"]');
			return [$checkbox?->hasAttribute('checked'), $checkbox?->hasAttribute('disabled')];
		};

		$this->assertEquals([FALSE, TRUE], $read($this->eUserMember), 'elle n\'est ni cochée ni proposée');
		$this->assertEquals([TRUE, TRUE], $read($this->eUserStaff), 'le témoin : un participant est coché');
		$this->assertEquals([FALSE, FALSE], $read($this->users[0]), 'le témoin : un membre qui n\'y est pas se propose');

		$this->assertTrue($this->invite($eTrial, [$this->eUserMember])->has('Participant::user.duplicate'), 'un envoi qui la nomme est refusé');
		$this->assertTrue($this->getState($eTrial, $this->eUserMember)['declined'], 'et son refus tient');

	}

	/** Retirée puis réinvitée par l'équipe, elle est invitée de nouveau. */
	public function testRemovedThenInvitedAgain(): void {

		$eTrial = $this->createOpenTrial();
		$this->decline($eTrial, $this->eUserMember);

		$action = $this->post('doDelete', $eTrial, $this->eUserMember, $this->eUserStaff);
		$this->assertTrue($action instanceof \ReloadAction, 'l\'équipe la retire, lu : '.$this->describeThrown($action));
		$this->assertTrue($this->invite($eTrial, [$this->eUserMember])->ok(), 'puis la réinvite');

		$this->assertEquals(['started' => FALSE, 'declined' => FALSE], $this->getState($eTrial, $this->eUserMember), 'son refus est effacé');
		$this->assertEquals(1, ParticipantLib::getToInvite()->find(fn(Participant $e) => $e->is($this->getParticipant($eTrial, $this->eUserMember)))->count(), 'une invitation va partir');

	}

	/**
	 * Ni l'onglet « Résultats » ni son adresse ne s'ouvrent à qui a refusé, essai privé ou public. Public, elle a comme
	 * tout membre le lien vers la page que tout le monde lit.
	 */
	public function testNoResults(): void {

		foreach([FALSE, TRUE] as $public) {

			$case = $public ? 'essai public' : 'essai privé';
			$eTrial = $this->createOpenTrial();

			if($public) {
				$eTrial['public'] = TRUE;
				TrialLib::update($eTrial, ['public']);
			}

			ParticipantLib::start($this->getParticipant($eTrial, $this->eUserStaff));
			$this->decline($eTrial, $this->eUserMember);
			$this->close($eTrial);

			$data = new \stdClass();
			$this->assertEquals('varieties', $this->open(TrialUi::url($eTrial), $this->eUserMember, $data), $case.' : l\'essai s\'ouvre sur ses variétés');
			$this->assertEquals([FALSE, $public], [$data->withResults, $data->eCommunity->notEmpty()], $case.' : sans résultats, et avec le lien public si la page existe');
			$this->assertEquals(\NotExistsAction::class, $this->open(TrialUi::url($eTrial, 'resultsByCriterion'), $this->eUserMember), $case.' : par l\'adresse');

			$this->setUser($this->eUserStaff);
			$this->assertTrue($this->getParticipant($eTrial, $this->eUserStaff)->assertResults(), $case.' : le témoin a les siens');

		}

	}

	/** La relance dit comment ne plus en recevoir, selon que la saisie est commencée ou non. */
	public function testReminderSaysHowToLeave(): void {

		$eTrial = $this->createOpenTrial();
		ParticipantLib::start($this->getParticipant($eTrial, $this->eUserStaff));

		$read = [];

		foreach(ParticipantLib::getToRemind($eTrial) as $eParticipant) {
			$text = implode("\n", array_filter(new MailUi()->getReminder($eParticipant, $eTrial, new Trial()), is_string(...)));
			$read[$eParticipant['user']['id']] = [str_contains($text, s("Ne pas participer")), str_contains($text, s("Quitter l'essai"))];
		}

		$this->assertEquals([TRUE, FALSE], $read[$this->eUserMember['id']], 'rien de commencé : refuser');
		$this->assertEquals([FALSE, TRUE], $read[$this->eUserStaff['id']], 'saisie commencée : quitter l\'essai, le seul geste qui lui reste');

	}

}
?>
