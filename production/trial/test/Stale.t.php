<?php
namespace trial;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les écritures validées par une page avant un geste concurrent, puis écrites après lui : chaque Lib
 * relit sous verrou ce que le geste a changé (l'état de l'essai, le rang, l'existence du participant
 * ou du critère) au lieu d'écrire sur ce que la page avait lu.
 *
 * Lancement : dev/test package=trial file=Stale
 */
class StaleTest extends SaisieDecorTest {

	use \structure\PageReplayFixture;

	/**
	 * Démarrer, clôturer et rouvrir par leur page, depuis un écran ouvert avant le même geste d'un autre
	 * membre de l'équipe : le refus porte son message, et l'essai garde l'état et la date de ce geste.
	 */
	public function testStatusRoutes(): void {

		$this->setClock('2026-06-01 10:00:00');

		$eTrial = $this->createTrial();
		$this->createVariety($eTrial, 'Variété A');
		$this->assertTrue($this->invite($eTrial, [$this->eUserMember])->ok(), 'un participant invité');

		$this->assertRoute('doStart', $eTrial, NULL, Trial::OPEN, 'un essai en préparation démarre');
		$this->assertRoute('doStart', $eTrial, 'Trial::start.status', Trial::OPEN, 'un essai démarré entre-temps');
		$this->assertRoute('doReopen', $eTrial, 'Trial::reopen.check', Trial::OPEN, 'un essai déjà rouvert');

		$this->assertRoute('doClose', $eTrial, NULL, Trial::CLOSED, 'un essai en cours se clôture');

		$this->setClock('2026-06-02 10:00:00');

		$this->assertRoute('doClose', $eTrial, 'Trial::close.check', Trial::CLOSED, 'un essai clôturé entre-temps');
		$this->assertRoute('doStart', $eTrial, 'Trial::start.status', Trial::CLOSED, 'un essai démarré puis clôturé entre-temps');
		$this->assertEquals('2026-06-01 10:00:00', TrialLib::getById($eTrial['id'])['closedAt'], 'la date de la première clôture reste');

		$this->assertRoute('doReopen', $eTrial, NULL, Trial::OPEN, 'un essai clôturé se rouvre');

	}

	public function testStartRouteAfterRemoval(): void {

		$eTrial = $this->createTrial();
		$this->createVariety($eTrial, 'Variété A');

		$this->assertRoute('doStart', $eTrial, 'Trial::start.participants', Trial::DRAFT, 'le dernier participant retiré entre-temps');

		$this->invite($eTrial, [$this->eUserMember]);
		VarietyLib::delete($this->getVariety($eTrial, 'Variété A'));

		$this->assertRoute('doStart', $eTrial, 'Trial::start.check', Trial::DRAFT, 'la dernière variété retirée entre-temps');

	}

	/**
	 * Un collègue démarre l'essai pendant qu'un autre le supprime : la suppression se refuse par sa raison, et l'essai
	 * garde ses participants, ses variétés et ses critères. Un essai en préparation se supprime toujours.
	 */
	public function testDeleteAfterStart(): void {

		$eTrial = $this->createTrial();
		$this->createVariety($eTrial, 'Variété A');
		$this->assertTrue($this->invite($eTrial, [$this->eUserMember])->ok(), 'un participant invité');

		$eTrialStale = TrialLib::getById($eTrial['id']);
		$this->assertTrue($eTrialStale->acceptDelete(), 'la page accepte la suppression, l\'essai étant en préparation');

		$count = fn(): array => [
			Participant::model()->whereTrial($eTrial)->count(),
			Variety::model()->whereTrial($eTrial)->count(),
			Criterion::model()->whereTrial($eTrial)->count(),
		];

		$counted = $count();
		$this->assertTrue(min($counted) > 0, 'l\'essai porte de quoi perdre, lu : '.json_encode($counted));

		$this->assertRoute('doStart', $eTrial, NULL, Trial::OPEN, 'le collègue démarre l\'essai');

		$fw = new \FailWatch();
		TrialLib::delete($eTrialStale);

		$this->assertTrue($fw->has('Trial::delete.started'), 'la suppression lue avant le démarrage se refuse');
		$this->assertEquals([Trial::OPEN, $counted], [TrialLib::getById($eTrial['id'])['status'] ?? NULL, $count()], 'rien n\'est effacé');

		$this->assertRoute('doDelete', $eTrial, 'Trial::delete.started', Trial::OPEN, 'un essai démarré entre-temps');
		$this->assertEquals($counted, $count(), 'par la page, rien n\'est effacé non plus');

		$eTrialDraft = $this->createTrial();

		$thrown = $this->playRoute('doDelete', $eTrialDraft, $this->eUserMember);
		$this->assertTrue($thrown instanceof \NotAllowedAction, 'un membre sans droit ne supprime pas, lu : '.$this->describeThrown($thrown));

		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasCommunityTrial', FALSE);

		$thrown = $this->playRoute('doDelete', $eTrialDraft, $this->eUserStaff);
		$this->assertTrue($thrown instanceof \NotExpectedAction, 'un groupe aux essais éteints ne supprime pas, lu : '.$this->describeThrown($thrown));

		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasCommunityTrial', TRUE);

		$this->assertTrue(TrialLib::getById($eTrialDraft['id'])->notEmpty(), 'aucun des deux refus n\'a effacé l\'essai');

		$thrown = $this->playRoute('doDelete', $eTrialDraft, $this->eUserStaff);
		$this->assertTrue($thrown instanceof \RedirectAction, 'un essai en préparation se supprime, lu : '.$this->describeThrown($thrown));
		$this->assertTrue(TrialLib::getById($eTrialDraft['id'])->empty(), 'et disparait');

	}

	/**
	 * L'état d'un essai ne se juge plus par la page, le droit et la fonctionnalité du groupe si.
	 */
	public function testStatusRoutesStayClosed(): void {

		$eTrial = $this->createOpenTrial();

		foreach([$this->eUserMember, $this->eUserOther, $this->eUserOutside] as $eUser) {

			$thrown = $this->playRoute('doClose', $eTrial, $eUser);
			$this->assertTrue($thrown instanceof \NotAllowedAction, 'le compte '.$eUser['id'].' ne clôture pas, lu : '.$this->describeThrown($thrown));

		}

		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasCommunityTrial', FALSE);

		$thrown = $this->playRoute('doClose', $eTrial, $this->eUserStaff);
		$this->assertTrue($thrown instanceof \NotExpectedAction, 'un groupe aux essais éteints ne clôture pas, lu : '.$this->describeThrown($thrown));

		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasCommunityTrial', TRUE);

		$this->assertRoute('doClose', $eTrial, NULL, Trial::CLOSED, 'le même envoi passe, les essais rallumés');

	}

	/**
	 * L'équipe retire un critère pendant que l'écran de saisie est ouvert : les autres valeurs de la variété
	 * s'enregistrent, le critère retiré ne reçoit rien, et la réponse dit le retrait, au champ quitté comme au
	 * bouton. Un critère d'un autre essai se dit de même, et ne reçoit rien non plus.
	 */
	public function testValueRoutesAfterCriterionDeleted(): void {

		$criteria = [
			[['type' => Criterion::NUMBER, 'name' => 'Poids moyen', 'unit' => 'g'], []],
			[['type' => Criterion::NUMBER, 'name' => 'Longueur', 'unit' => 'cm'], []],
		];

		$eTrial = $this->createOpenTrial($criteria);
		$eCriterionForeign = $this->getCriterion($this->createOpenTrial($criteria), 'Poids moyen');

		$eParticipant = $this->getParticipantStarted($eTrial, $this->eUserMember);
		$eVariety = $this->getVariety($eTrial, 'Variété A');
		$eCriterionDeleted = $this->getCriterion($eTrial, 'Poids moyen');
		$eCriterionKept = $this->getCriterion($eTrial, 'Longueur');

		// L'écran a été rendu avec ces critères : il les poste tous, comme il poste leurs champs.
		$getInput = fn(array $criteriaPosted, string $number) => [
			'participant' => (string)$eParticipant['id'],
			'variety' => (string)$eVariety['id'],
			'criteria' => array_map(fn(Criterion $eCriterion) => (string)$eCriterion['id'], $criteriaPosted),
			'number' => array_merge(...array_map(fn(Criterion $eCriterion) => [Value::getIndex($eVariety, $eCriterion) => $number], $criteriaPosted)),
		];

		$getKept = fn(): ?float => $this->getValue($eParticipant, $eVariety, $eCriterionKept)['number'] ?? NULL;

		$routes = [
			'doSave' => $this->eUserMember,
			'doCorrect' => $this->eUserStaff,
		];

		$number = 10;

		foreach($routes as $name => $eUser) {

			$thrown = $this->playPage('trial/value', $name, $eUser, $getInput([$eCriterionDeleted, $eCriterionKept], (string)++$number));
			$this->assertTrue($thrown instanceof \ViewAction, $name.', aucun critère retiré : la réponse est la carte, lu : '.$this->describeThrown($thrown));
			$this->assertEquals((float)$number, $getKept(), $name.' : la valeur est enregistrée');

		}

		CriterionLib::delete($eCriterionDeleted);

		foreach($routes as $name => $eUser) {

			foreach([
				'le champ quitté' => [$eCriterionDeleted, []],
				'le bouton' => [$eCriterionDeleted, ['submitted' => '1']],
				'un critère d\'un autre essai' => [$eCriterionForeign, []],
			] as $case => [$eCriterionGone, $submitted]) {

				$thrown = $this->playPage('trial/value', $name, $eUser, $getInput([$eCriterionGone, $eCriterionKept], (string)++$number) + $submitted);

				$this->assertFailed('Value::criterion.deleted', $thrown, $name.', '.$case);
				$this->assertEquals((float)$number, $getKept(), $name.', '.$case.' : l\'autre valeur est enregistrée');
				$this->assertEquals(0, Value::model()->whereParticipant($eParticipant)->whereCriterion('IN', [$eCriterionDeleted['id'], $eCriterionForeign['id']])->count(), $name.', '.$case.' : rien sur le critère absent');

			}

			$thrown = $this->playPage('trial/value', $name, $eUser, $getInput([$eCriterionKept], (string)++$number));
			$this->assertTrue($thrown instanceof \ViewAction, $name.' : la page rechargée enregistre sans refus, lu : '.$this->describeThrown($thrown));
			$this->assertEquals((float)$number, $getKept());

		}

		// Le compte qui n'a pas le droit n'apprend pas le retrait : l'équipe ne saisit pas à la place du membre, ni lui comme elle.
		foreach([
			['doSave', $this->eUserStaff],
			['doSave', $this->eUserOther],
			['doCorrect', $this->eUserMember],
			['doCorrect', $this->eUserOther],
		] as [$name, $eUser]) {

			$thrown = $this->playPage('trial/value', $name, $eUser, $getInput([$eCriterionDeleted, $eCriterionKept], '99'));
			$this->assertTrue($thrown instanceof \NotAllowedAction, $name.' par le compte '.$eUser['id'].' reste une erreur, lu : '.$this->describeThrown($thrown));

		}

		$this->assertEquals((float)$number, $getKept(), 'et rien n\'est écrit');

	}

	/**
	 * Le retrait passé entre la construction de la saisie et son écriture, que la page ne voit pas : la case du critère
	 * retiré est écartée sous verrou, et les autres s'écrivent.
	 */
	public function testSaveKeepsOthersAfterCriterionDeleted(): void {

		$eTrial = $this->createOpenTrial([
			[['type' => Criterion::NUMBER, 'name' => 'Poids moyen', 'unit' => 'g'], []],
			[['type' => Criterion::NUMBER, 'name' => 'Longueur', 'unit' => 'cm'], []],
		]);

		$eParticipant = $this->getParticipantStarted($eTrial, $this->eUserMember);
		$eVariety = $this->getVariety($eTrial, 'Variété A');
		$eCriterionDeleted = $this->getCriterion($eTrial, 'Poids moyen');
		$eCriterionKept = $this->getCriterion($eTrial, 'Longueur');

		$this->setUser($this->eUserMember);

		$values = ValueLib::buildForVariety($eParticipant, $eVariety, new \Collection([$eCriterionDeleted['id'] => $eCriterionDeleted, $eCriterionKept['id'] => $eCriterionKept]), [
			'number' => [
				Value::getIndex($eVariety, $eCriterionDeleted) => '12',
				Value::getIndex($eVariety, $eCriterionKept) => '30',
			],
		]);

		$this->setUser($this->eUserStaff);
		CriterionLib::delete($eCriterionDeleted);
		$this->setUser($this->eUserMember);

		$fw = new \FailWatch();
		ValueLib::saveForVariety($eParticipant, $eVariety, $values, FALSE);

		$this->assertTrue($fw->has('Value::criterion.deleted'), 'le retrait est dit, lu : '.json_encode($fw->get()));
		$this->assertEquals(30.0, (float)($this->getValue($eParticipant, $eVariety, $eCriterionKept)['number'] ?? 0), 'l\'autre valeur est enregistrée');
		$this->assertEquals(0, Value::model()->whereCriterion($eCriterionDeleted)->count(), 'le critère retiré ne reçoit rien');

	}

	/**
	 * L'essai se clôture, ou le groupe éteint ses essais, pendant que le panneau de la photo est ouvert : l'envoi dit que
	 * la saisie est fermée. Le panneau d'un essai clôturé, lui, ne s'ouvre pas.
	 */
	public function testPhotoRoutesAfterClose(): void {

		$eTrial = $this->createOpenTrial([
			[['type' => Criterion::NUMBER, 'name' => 'Poids moyen', 'unit' => 'g', 'hasPhotos' => 1], []],
		]);

		$eParticipant = $this->getParticipantStarted($eTrial, $this->eUserMember);

		$getInput = function(\user\User $eUser) use($eTrial, $eParticipant): array {

			$this->setUser($eUser);

			return [
				'participant' => (string)$eParticipant['id'],
				'variety' => (string)$this->getVariety($eTrial, 'Variété A')['id'],
				'criterion' => (string)$this->getCriterion($eTrial, 'Poids moyen')['id'],
				'hash' => $this->createMedia(),
				'takenAt' => \Clock::date(),
			];

		};

		$count = fn(): int => Photo::model()->whereParticipant($eParticipant)->count();

		TrialLib::close(TrialLib::getById($eTrial['id']));

		$this->assertFailed('Photo::trial.closed', $this->playPage('trial/photo', 'doCreate', $this->eUserMember, $getInput($this->eUserMember)), 'doCreate, essai clôturé entre-temps');
		$this->assertEquals(0, $count(), 'aucune photo sur l\'essai clôturé');

		$thrown = $this->playPage('trial/photo', 'create', $this->eUserMember, $getInput($this->eUserMember), 'GET');
		$this->assertTrue($thrown instanceof \NotExpectedAction, 'le panneau d\'un essai clôturé ne s\'ouvre pas, lu : '.$this->describeThrown($thrown));

		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasCommunityTrial', FALSE);

		$this->assertFailed('Photo::trial.closed', $this->playPage('trial/photo', 'doCorrectCreate', $this->eUserStaff, $getInput($this->eUserStaff)), 'doCorrectCreate, essais éteints entre-temps');
		$this->assertEquals(0, $count(), 'aucune photo, les essais éteints');

		foreach([
			['doCreate', $this->eUserStaff],
			['doCreate', $this->eUserOther],
			['doCorrectCreate', $this->eUserMember],
			['doCorrectCreate', $this->eUserOther],
		] as [$name, $eUser]) {

			$thrown = $this->playPage('trial/photo', $name, $eUser, $getInput($eUser));
			$this->assertTrue($thrown instanceof \NotAllowedAction, $name.' par le compte '.$eUser['id'].' reste une erreur, lu : '.$this->describeThrown($thrown));

		}

		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasCommunityTrial', TRUE);

		$thrown = $this->playPage('trial/photo', 'doCorrectCreate', $this->eUserStaff, $getInput($this->eUserStaff));
		$this->assertTrue($thrown instanceof \ViewAction, 'l\'équipe corrige un essai clôturé, lu : '.$this->describeThrown($thrown));

		TrialLib::reopen(TrialLib::getById($eTrial['id']));

		$thrown = $this->playPage('trial/photo', 'doCreate', $this->eUserMember, $getInput($this->eUserMember));
		$this->assertTrue($thrown instanceof \ViewAction, 'le participant pose sa photo, l\'essai rouvert, lu : '.$this->describeThrown($thrown));
		$this->assertEquals(2, $count(), 'une photo chacun');

	}

	/**
	 * L'essai démarre, se remplit ou se clôture pendant que l'équipe a son écran ouvert : chaque geste de sa composition
	 * et l'invitation disent pourquoi ils sont refusés, et rien ne s'écrit. Un compte sans droit garde son erreur, et
	 * n'apprend pas l'état de l'essai ; un groupe aux essais éteints garde la sienne.
	 */
	public function testCompositionRoutesAfterStart(): void {

		$cPlant = \reference\PlantLib::getByFqns(['pomme']);

		if($this->assertDecorPresent($cPlant->count() === 1, 'la pomme au référentiel') === FALSE) {
			return;
		}

		$eTrial = $this->createTrial($cPlant->first());

		$this->assertTrue($this->createVariety($eTrial, 'Variété A')->ok(), 'une première variété');
		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::RATING, 'name' => 'Critère A'])->ok(), 'un premier critère');
		$this->assertTrue($this->invite($eTrial, [$this->eUserMember])->ok(), 'un participant invité');

		$trial = ['trial' => (string)$eTrial['id']];

		$routes = [
			'variety:doCreate' => $trial + ['name' => 'Variété B'],
			'criterion:doCreate' => $trial + ['type' => Criterion::RATING, 'name' => 'Critère B', 'hasNote' => '0', 'hasPhotos' => '0'],
			'criterion:doCreateProposed' => $trial + ['proposed' => ['scab']],
			'variety:doDelete' => ['id' => (string)$this->getVariety($eTrial, 'Variété A')['id']],
			'criterion:doDelete' => ['id' => (string)$this->getCriterion($eTrial, 'Critère A')['id']],
			'participant:doCreateCollection' => $trial + ['users' => [(string)$this->eUserStaff['id']]],
		];

		$getComposition = fn(): array => [
			array_values(VarietyLib::getByTrial($eTrial)->getColumn('name')),
			array_values(CriterionLib::getByTrial($eTrial)->getColumn('name')),
			Participant::model()->whereTrial($eTrial)->count(),
		];

		$composition = $getComposition();

		$play = function(string $route, \user\User $eUser) use($routes): \Throwable {
			[$page, $name] = explode(':', $route);
			return $this->playPage('trial/'.$page, $name, $eUser, $routes[$route]);
		};

		$assertRefused = function(array $fails, string $case) use($play, $getComposition, $composition): void {

			foreach($fails as $route => $fail) {
				$this->assertFailed($fail, $play($route, $this->eUserStaff), $route.', '.$case);
				$this->assertEquals($composition, $getComposition(), $route.', '.$case.' : rien n\'est écrit');
			}

		};

		TrialLib::start(TrialLib::getById($eTrial['id']));
		$this->assertEquals(Trial::OPEN, TrialLib::getById($eTrial['id'])['status'], 'l\'essai est démarré');

		$assertRefused([
			'variety:doCreate' => 'Variety::create.started',
			'criterion:doCreate' => 'Criterion::create.started',
			'criterion:doCreateProposed' => 'Criterion::create.started',
			'variety:doDelete' => 'Variety::trial.started',
		], 'l\'essai démarré entre-temps');

		TrialLib::close(TrialLib::getById($eTrial['id']));

		$assertRefused([
			'criterion:doDelete' => 'Criterion::trial.closed',
			'participant:doCreateCollection' => 'Participant::trial.closed',
		], 'l\'essai clôturé entre-temps');

		foreach(array_keys($routes) as $route) {

			foreach([$this->eUserMember, $this->eUserOther, $this->eUserOutside] as $eUser) {
				$thrown = $play($route, $eUser);
				$this->assertTrue($thrown instanceof \NotAllowedAction, $route.' par le compte '.$eUser['id'].' reste une erreur, lu : '.$this->describeThrown($thrown));
			}

		}

		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasCommunityTrial', FALSE);

		foreach(array_keys($routes) as $route) {
			$thrown = $play($route, $this->eUserStaff);
			$this->assertTrue($thrown instanceof \NotExpectedAction, $route.', essais éteints, lu : '.$this->describeThrown($thrown));
		}

		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasCommunityTrial', TRUE);

		$this->assertEquals($composition, $getComposition(), 'aucun de ces refus n\'a rien écrit');

		// La cause retirée, les mêmes envois passent. L'état se repose en base : un essai démarré ne revient pas en préparation.
		Trial::model()->update($eTrial, ['status' => Trial::DRAFT]);

		foreach(array_keys($routes) as $route) {
			$thrown = $play($route, $this->eUserStaff);
			$this->assertTrue($thrown instanceof \ViewAction or $thrown instanceof \ReloadAction, $route.' passe sur un essai en préparation, lu : '.$this->describeThrown($thrown));
		}

		$this->assertEquals([['Variété B'], TRUE, 2], [$getComposition()[0], in_array('Critère B', $getComposition()[1], TRUE) and in_array('Critère A', $getComposition()[1], TRUE) === FALSE, $getComposition()[2]], 'et la composition a changé');

	}

	/**
	 * Un collègue remplit l'essai pendant que le champ d'ajout est encore à l'écran : l'ajout dit le plafond. La note
	 * globale, qu'aucun écran ne propose de retirer, garde son erreur.
	 */
	public function testCompositionRoutesWhenFull(): void {

		$eTrial = $this->createTrial();

		for($position = VarietyLib::getByTrial($eTrial)->count(); $position < TrialSetting::VARIETIES_MAX; $position++) {
			$this->createVariety($eTrial, 'Variété '.$position);
		}

		for($position = CriterionLib::getByTrial($eTrial)->count(); $position < TrialSetting::CRITERIA_MAX; $position++) {
			$this->createCriterion($eTrial, ['type' => Criterion::RATING, 'name' => 'Critère '.$position]);
		}

		$getCounts = fn(): array => [VarietyLib::getByTrial($eTrial)->count(), CriterionLib::getByTrial($eTrial)->count()];
		$this->assertEquals([TrialSetting::VARIETIES_MAX, TrialSetting::CRITERIA_MAX], $getCounts(), 'l\'essai est plein');

		$trial = ['trial' => (string)$eTrial['id']];

		$this->assertFailed('Variety::trial.max', $this->playPage('trial/variety', 'doCreate', $this->eUserStaff, $trial + ['name' => 'Une de trop']), 'variety:doCreate');
		$this->assertFailed('Criterion::trial.max', $this->playPage('trial/criterion', 'doCreate', $this->eUserStaff, $trial + ['type' => Criterion::RATING, 'name' => 'Un de trop', 'hasNote' => '0', 'hasPhotos' => '0']), 'criterion:doCreate');

		$thrown = $this->playPage('trial/criterion', 'doDelete', $this->eUserStaff, ['id' => (string)$this->getOverall($eTrial)['id']]);
		$this->assertTrue($thrown instanceof \NotExpectedAction, 'la note globale ne se retire pas, lu : '.$this->describeThrown($thrown));

		$this->assertEquals([TrialSetting::VARIETIES_MAX, TrialSetting::CRITERIA_MAX], $getCounts(), 'rien n\'est écrit');

	}

	private function playPage(string $page, string $name, \user\User $eUser, array $input, string $method = 'POST'): \Throwable {

		\structure\MemberLib::clearCache();

		return $this->replayPage($page, $name, $method, $eUser, $input);

	}

	private function assertFailed(string $fail, \Throwable $thrown, string $case): void {

		$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has($fail), $case.' : refus nommé '.$fail.', lu : '.$this->describeThrown($thrown));
		$this->assertTrue(AlertUi::getError($fail, []) !== NULL, $fail.' a son message');

	}

	private function playRoute(string $name, Trial $eTrial, \user\User $eUser): \Throwable {
		return $this->playPage('trial/trial', $name, $eUser, ['id' => (string)$eTrial['id']]);
	}

	private function assertRoute(string $name, Trial $eTrial, ?string $fail, string $status, string $case): void {

		$thrown = $this->playRoute($name, $eTrial, $this->eUserStaff);

		if($fail === NULL) {
			$this->assertTrue($thrown instanceof \ReloadAction, $name.', '.$case.', lu : '.$this->describeThrown($thrown));
		} else {
			$this->assertFailed($fail, $thrown, $name.', '.$case);
		}

		$this->assertEquals($status, TrialLib::getById($eTrial['id'])['status'], $name.', '.$case.' : l\'état de l\'essai');

	}

	public function testCriterionDeleteAfterClose(): void {

		$eTrial = $this->createOpenTrial([
			[['type' => Criterion::NUMBER, 'name' => 'Poids moyen', 'unit' => 'g'], []],
		]);

		$eCriterion = $this->getCriterion($eTrial, 'Poids moyen');
		$this->assertTrue($eCriterion->assertDelete(), 'la page accepte le retrait sur l\'essai en cours');

		TrialLib::close(TrialLib::getById($eTrial['id']));

		$fw = new \FailWatch();
		CriterionLib::delete($eCriterion);

		$this->assertTrue($fw->has('Criterion::trial.closed'), 'la clôture passée entre-temps refuse le retrait');
		$this->assertEquals(1, Criterion::model()->whereId($eCriterion)->count(), 'le critère reste dans l\'essai clôturé');

	}

	public function testCriterionDeletePositions(): void {

		$eTrial = $this->createTrial();

		foreach(['Critère A', 'Critère B', 'Critère C'] as $name) {
			$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::RATING, 'name' => $name])->ok());
		}

		// Les deux lus avec leur rang par deux pages, avant l'un ou l'autre retrait.
		$eCriterionA = $this->getCriterion($eTrial, 'Critère A');
		$eCriterionB = $this->getCriterion($eTrial, 'Critère B');

		CriterionLib::delete($eCriterionA);
		CriterionLib::delete($eCriterionB);

		$positions = CriterionLib::getByTrial($eTrial)->getColumn('position');

		$this->assertEquals(range(0, count($positions) - 1), $positions, 'les rangs restent de 0 à n-1 après deux retraits lus ensemble');

	}

	public function testVarietyDelete(): void {

		$eTrial = $this->createTrial();

		foreach(['Variété A', 'Variété B', 'Variété C'] as $name) {
			$this->assertTrue($this->createVariety($eTrial, $name)->ok());
		}

		$eVarietyA = $this->getVariety($eTrial, 'Variété A');
		$eVarietyB = $this->getVariety($eTrial, 'Variété B');

		VarietyLib::delete($eVarietyA);
		VarietyLib::delete($eVarietyB);

		$this->assertEquals([0], VarietyLib::getByTrial($eTrial)->getColumn('position'), 'la variété restante reprend le premier rang');

		$eTrialOpen = $this->createOpenTrial();
		$eVariety = $this->getVariety($eTrialOpen, 'Variété A');

		$fw = new \FailWatch();
		VarietyLib::delete($eVariety);

		$this->assertTrue($fw->has('Variety::trial.started'), 'un essai lancé entre-temps refuse le retrait');
		$this->assertEquals(1, Variety::model()->whereId($eVariety)->count(), 'la variété reste');

	}

	public function testSaveAfterParticipantDeleted(): void {

		$eTrial = $this->createOpenTrial();

		$this->setUser($this->eUserMember);

		$eParticipant = $this->getParticipantStarted($eTrial, $this->eUserMember);
		$eVariety = $this->getVariety($eTrial, 'Variété A');
		$eCriterion = $this->getOverall($eTrial);

		$values = ValueLib::buildForVariety($eParticipant, $eVariety, new \Collection([$eCriterion['id'] => $eCriterion]), [
			'rating' => [Value::getIndex($eVariety, $eCriterion) => 4],
		]);

		ParticipantLib::delete($eParticipant);

		$fw = new \FailWatch();
		ValueLib::saveForVariety($eParticipant, $eVariety, $values, FALSE);

		$this->assertTrue($fw->has('Value::participant.left'), 'la saisie d\'un participant retiré entre-temps est refusée');
		$this->assertEquals(0, Value::model()->whereParticipant($eParticipant)->count(), 'aucune case sans participant');

		$fw = new \FailWatch();
		ParticipantVarietyLib::updateNotGrown($eParticipant, $eVariety, TRUE, FALSE);

		$this->assertTrue($fw->has('ParticipantVariety::participant.deleted'), '« non cultivée » est refusée de même');
		$this->assertEquals(0, ParticipantVariety::model()->whereParticipant($eParticipant)->count(), 'aucune ligne sans participant');

	}

	public function testSaveAfterCriterionDeleted(): void {

		$eTrial = $this->createOpenTrial([
			[['type' => Criterion::NUMBER, 'name' => 'Poids moyen', 'unit' => 'g', 'hasPhotos' => 1], []],
		]);

		$this->setUser($this->eUserMember);

		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);
		ParticipantLib::start($eParticipant);
		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);

		$eVariety = $this->getVariety($eTrial, 'Variété A');
		$eCriterion = $this->getCriterion($eTrial, 'Poids moyen');

		$values = ValueLib::buildForVariety($eParticipant, $eVariety, new \Collection([$eCriterion['id'] => $eCriterion]), [
			'number' => [Value::getIndex($eVariety, $eCriterion) => '12'],
		]);

		$ePhoto = new Photo([
			'participant' => $eParticipant,
			'variety' => $eVariety,
			'criterion' => $eCriterion,
		]);

		$ePhoto->build(PhotoLib::getPropertiesCreate(), ['hash' => $this->createMedia(), 'takenAt' => \Clock::date()], new \PropertyList('create'));

		$this->setUser($this->eUserStaff);
		CriterionLib::delete($eCriterion);
		$this->setUser($this->eUserMember);

		$fw = new \FailWatch();
		ValueLib::saveForVariety($eParticipant, $eVariety, $values, FALSE);

		$this->assertTrue($fw->has('Value::criterion.deleted'), 'une case sur un critère retiré entre-temps est refusée');
		$this->assertEquals(0, Value::model()->whereCriterion($eCriterion)->count(), 'aucune case sur le critère retiré');

		$fw = new \FailWatch();
		PhotoLib::create($ePhoto);

		$this->assertTrue($fw->has('Photo::criterion.deleted'), 'une photo sur un critère retiré entre-temps est refusée');
		$this->assertEquals(0, Photo::model()->whereCriterion($eCriterion)->count(), 'aucune photo sur le critère retiré');

	}

	public function testPhotoAfterClose(): void {

		$eTrial = $this->createOpenTrial([
			[['type' => Criterion::NUMBER, 'name' => 'Poids moyen', 'unit' => 'g', 'hasPhotos' => 1], []],
		]);

		$this->setUser($this->eUserMember);

		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);
		ParticipantLib::start($eParticipant);
		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);

		$eVariety = $this->getVariety($eTrial, 'Variété A');
		$eCriterion = $this->getCriterion($eTrial, 'Poids moyen');

		$this->assertTrue($this->createPhoto($eParticipant, $eVariety, $eCriterion, $this->createMedia())->ok(), 'photo déposée');

		$ePhotoId = Photo::model()->whereParticipant($eParticipant)->getValue('id');

		// Lue par la page du participant, qui l'accepte tant que l'essai est en cours.
		$ePhoto = PhotoLib::getById($ePhotoId);
		$this->assertTrue($ePhoto->assertDelete(), 'la page accepte le retrait');

		TrialLib::close(TrialLib::getById($eTrial['id']));

		$ePhoto['caption'] = 'Après la clôture';

		$fw = new \FailWatch();
		PhotoLib::update($ePhoto, ['caption']);

		$this->assertTrue($fw->has('Photo::trial.closed'), 'la retouche du participant passée après la clôture est refusée');

		$fw = new \FailWatch();
		PhotoLib::delete($ePhoto);

		$this->assertTrue($fw->has('Photo::trial.closed'), 'son retrait aussi');
		$this->assertEquals(1, Photo::model()->whereId($ePhotoId)->count(), 'la photo reste dans l\'essai clôturé');

		$this->setUser($this->eUserStaff);

		$fw = new \FailWatch();
		PhotoLib::delete(PhotoLib::getById($ePhotoId));

		$this->assertTrue($fw->ok(), 'l\'équipe corrige encore un essai clôturé');
		$this->assertEquals(0, Photo::model()->whereId($ePhotoId)->count(), 'et retire la photo');

	}

}
?>
