<?php
namespace trial;

require_once __DIR__.'/../../../main/main/test/ScriptFailureFixture.php';

/**
 * Ce que les écrans d'un essai disent de son état, et de la saisie de la personne qui les lit : la porte vers sa
 * saisie sur la liste et sur la fiche, la confirmation de la clôture, l'adresse de la page publique, l'essai clôturé
 * qui n'attend plus rien, ce qui manque pour démarrer, les participants d'un essai en préparation, la date de la
 * dernière relance, qui lit le nom d'un participant, la question sans réponse, la réponse du bouton « Sauvegarder », et
 * ce que lit la personne dont la valeur n'est pas enregistrée. Chaque page se joue par son adresse et se rend par sa vue.
 *
 * Le clic sur « Sauvegarder » pendant qu'un champ s'enregistre vit dans le navigateur (`static/js/entry.js`) : il
 * s'éprouve dans Chrome.
 *
 * Lancement : dev/test package=trial file=State
 */
class StateTest extends SaisieDecorTest {

	use \main\ScriptFailureFixture;

	/**
	 * Les états d'une saisie : le lien de la liste y mène et dit s'il reste à commencer, à reprendre ou à relire, et la fiche
	 * a son onglet dans les mêmes cas.
	 */
	public function testEntryDoor(): void {

		$eTrial = $this->createOpenTrial();

		$this->assertDoor($eTrial, $this->eUserMember, s("Commencer ma saisie"), 'invité, rien de commencé');

		ParticipantLib::start($this->getParticipant($eTrial, $this->eUserMember));
		$this->assertDoor($eTrial, $this->eUserMember, s("Reprendre ma saisie"), 'saisie commencée');

		ParticipantLib::finish($this->getParticipant($eTrial, $this->eUserMember));
		$this->assertDoor($eTrial, $this->eUserMember, s("Relire ma saisie"), 'saisie terminée');
		$this->assertDoor($eTrial, $this->eUserStaff, s("Commencer ma saisie"), 'chacun a la sienne : l\'équipe n\'a pas commencé');

		// L'essai se clôture sur une saisie commencée et sur une autre qui ne l'a jamais été.
		$eTrialClosed = $this->createOpenTrial();
		ParticipantLib::start($this->getParticipant($eTrialClosed, $this->eUserMember));
		TrialLib::close(TrialLib::getById($eTrialClosed['id']));

		$this->assertDoor($eTrialClosed, $this->eUserMember, s("Relire ma saisie"), 'essai clôturé, saisie commencée');
		$this->assertDoor($eTrialClosed, $this->eUserStaff, NULL, 'essai clôturé, saisie jamais commencée');

	}

	/** Qui ne participe pas n'a aucune porte, l'équipe comprise, sur un essai que quelqu'un d'autre remplit. */
	public function testNoDoorWithoutParticipation(): void {

		$eTrial = $this->createOpenTrial();
		ParticipantLib::delete($this->getParticipant($eTrial, $this->eUserStaff));

		$this->assertDoor($eTrial, $this->eUserMember, s("Commencer ma saisie"), 'le participant, lui, l\'a');
		$this->assertDoor($eTrial, $this->eUserStaff, NULL, 'l\'équipe qui ne participe pas');

	}

	/** La liste range chaque participation sous son essai : deux essais, deux états. */
	public function testDoorByTrial(): void {

		$eTrialStarted = $this->createOpenTrial();
		$eTrialWaiting = $this->createOpenTrial();

		ParticipantLib::start($this->getParticipant($eTrialStarted, $this->eUserMember));

		$html = $this->renderPage($this->eUserMember, 'groupe/'.$this->eStructureA['id'].'/essais');

		$this->assertEquals(s("Reprendre ma saisie"), $this->getDoor($html, $eTrialStarted), 'l\'essai commencé se reprend');
		$this->assertEquals(s("Commencer ma saisie"), $this->getDoor($html, $eTrialWaiting), 'l\'autre se commence');

	}

	/**
	 * L'invitation mène encore à la saisie une fois l'essai clôturé : elle ne propose plus de commencer, que
	 * l'écriture refuserait.
	 */
	public function testClosedNeverStarted(): void {

		$eTrial = $this->createOpenTrial();
		$path = ltrim(ParticipantUi::urlEntry($eTrial), '/');

		$this->assertTrue(str_contains($this->renderPage($this->eUserMember, $path), 'data-ajax="/trial/participant:doStart"'), 'en cours, la saisie se commence');

		TrialLib::close(TrialLib::getById($eTrial['id']));

		$html = $this->renderPage($this->eUserMember, $path);

		$this->assertFalse(str_contains($html, 'data-ajax="/trial/participant:doStart"'), 'clôturé, elle ne se commence plus');
		$this->assertTrue(str_contains($html, s("L'essai est clôturé, vous ne pouvez plus commencer votre saisie.")), 'et la page dit pourquoi');

	}

	/**
	 * La clôture est sans retour pour qui n'a pas terminé, publie un essai coché et ouvre les moyennes d'un essai privé à ses
	 * participants : sa confirmation compte les uns et dit qui lira les résultats. À deux participants, aucune moyenne
	 * n'atteindra le seuil, et la confirmation n'en annonce pas.
	 */
	public function testCloseConfirm(): void {

		$this->setClock('2026-06-30 18:00:00');

		$eTrial = $this->createOpenTrial();

		$this->assertCloseConfirm($eTrial, p("{value} participant n'a pas terminé.", "{value} participants n'ont pas terminé.", 2), NULL, 'deux participants, essai privé');

		// Un troisième participant, dont l'adhésion se pose comme dans `TrialDecorTest`, sans build().
		\structure\MemberLib::create(new \structure\Member([
			'user' => $this->eUserOutside,
			'structure' => $this->eStructureA,
			'role' => \structure\RoleLib::getOne($this->eStructureA, 'member'),
			'status' => \structure\Member::IN,
		]));

		$this->setUser($this->eUserStaff);
		$this->assertTrue($this->invite($eTrial, [$this->eUserOutside])->ok(), 'troisième participant invité');
		$this->assertCloseConfirm($eTrial, p("{value} participant n'a pas terminé.", "{value} participants n'ont pas terminé.", 3), 'participants', 'trois participants, essai privé');

		foreach([$this->eUserMember, $this->eUserStaff, $this->eUserOutside] as $position => $eUser) {

			ParticipantLib::start($this->getParticipant($eTrial, $eUser));
			ParticipantLib::finish($this->getParticipant($eTrial, $eUser));

			$this->assertCloseConfirm($eTrial, $position < 2 ? p("{value} participant n'a pas terminé.", "{value} participants n'ont pas terminé.", 2 - $position) : NULL, 'participants', ($position + 1).' saisie terminée');

		}

		$this->setPublic($eTrial);
		$this->assertCloseConfirm($eTrial, NULL, 'public', 'essai coché public');

		TrialLib::close(TrialLib::getById($eTrial['id']));
		TrialLib::reopen(TrialLib::getById($eTrial['id']));
		$this->assertCloseConfirm($eTrial, NULL, NULL, 'essai rouvert, déjà public');

	}

	/** L'adresse de la page publique se donne à l'équipe comme aux membres, dès que la page répond et pas avant. */
	public function testPublicLink(): void {

		$this->setClock('2026-06-30 18:00:00');

		$eTrial = $this->createOpenTrial();
		$this->setPublic($eTrial);

		$link = 'href="'.TrialPublicUi::url(\structure\CommunityLib::getByStructure($this->eStructureA), $eTrial).'"';
		$path = ltrim(TrialUi::url($eTrial), '/');

		$this->assertFalse(str_contains($this->renderPage($this->eUserStaff, $path), $link), 'en cours, la page publique n\'existe pas encore');

		TrialLib::close(TrialLib::getById($eTrial['id']));

		foreach([[$this->eUserStaff, 'l\'équipe'], [$this->eUserMember, 'un membre']] as [$eUser, $who]) {
			$this->assertTrue(str_contains($this->renderPage($eUser, $path), $link), 'publié, '.$who.' a son adresse');
		}

		$eTrialPrivate = $this->createOpenTrial();
		TrialLib::close(TrialLib::getById($eTrialPrivate['id']));

		$this->assertFalse(str_contains($this->renderPage($this->eUserStaff, ltrim(TrialUi::url($eTrialPrivate), '/')), '/essais/'.$eTrialPrivate['id'].'" target="_blank"'), 'un essai privé n\'en a pas');

		// Le statut que `StructureLib::close()` pose, sans ses observateurs, que le test ne juge pas.
		\structure\Structure::model()->update($this->eStructureA, ['status' => \structure\Structure::CLOSED]);
		$this->assertFalse(str_contains($this->renderPage($this->eUserStaff, $path), $link), 'le groupe fermé ne publie plus, le lien mènerait à une page absente');

	}

	/**
	 * Un essai clôturé n'attend plus de saisie : ni sa date limite, ni sa relance ne se lisent plus nulle part, pour
	 * personne, et la date de clôture prend leur place.
	 */
	public function testClosedExpectsNothing(): void {

		$this->setClock('2026-06-01 10:00:00');

		$eTrial = $this->createOpenTrial();
		$this->setDeadline($eTrial, '2026-07-15');
		$this->setPublic($eTrial);

		foreach([$this->eUserMember, $this->eUserStaff] as $eUser) {
			ParticipantLib::start($this->getParticipant($eTrial, $eUser));
		}

		$settings = ltrim(TrialUi::url($eTrial, 'settings'), '/');

		// Par page : qui la lit, son adresse, ce qu'elle dit de la date limite, puis de la clôture.
		$pages = [
			'la synthèse' => [$this->eUserStaff, ltrim(TrialUi::url($eTrial), '/'), s("En cours jusqu'au {value}", '15/07'), s("Clôturé le {value}", '30/06')],
			'les réglages' => [$this->eUserMember, $settings, '15/07/2026', '30/06/2026'],
			'la saisie' => [$this->eUserMember, ltrim(ParticipantUi::urlEntry($eTrial), '/'), '15/07/2026', NULL],
		];
		$reminder = s("{value} jours avant la date limite", 7);

		foreach($pages as $page => [$eUser, $path, $deadline]) {
			$this->assertTrue(str_contains($this->renderPage($eUser, $path), $deadline), 'en cours, '.$page.' donne la date limite');
		}

		$this->assertTrue(str_contains($this->renderPage($this->eUserStaff, $settings), $reminder), 'et l\'équipe lit la relance à venir dans les réglages');

		$participants = ltrim(TrialUi::url($eTrial, 'participants'), '/');
		$inProgress = '<span class="badge badge-info badge-dot badge-text-sm-down">'.s("En cours").'</span>';
		$this->assertEquals(2, substr_count($this->renderPage($this->eUserStaff, $participants), $inProgress), 'deux saisies sont en cours');

		$this->setClock('2026-06-30 18:00:00');
		TrialLib::close(TrialLib::getById($eTrial['id']));

		$pagePublic = 'reseau/'.\structure\CommunityLib::getByStructure($this->eStructureA)['fqn'].'/essais/'.$eTrial['id'];
		$pages['la page publique'] = [new \user\User(), $pagePublic, '15/07/2026', '30/06/2026'];
		$pages['les réglages, pour l\'équipe'] = [$this->eUserStaff, $settings, '15/07/2026', '30/06/2026'];

		foreach($pages as $page => [$eUser, $path, $deadline, $closed]) {

			$html = $this->renderPage($eUser, $path);

			$this->assertFalse(str_contains($html, $deadline), 'clôturé, '.$page.' ne donne plus la date limite');
			$this->assertFalse(str_contains($html, $reminder), 'ni la relance, sur '.$page);

			if($closed !== NULL) {
				$this->assertTrue(str_contains($html, $closed), 'et dit quand il a été clôturé, sur '.$page);
			}

		}

		$this->assertEquals(0, substr_count($this->renderPage($this->eUserStaff, $participants), $inProgress), 'plus aucune saisie n\'est en cours');

		// Rouvert, l'essai garde sa page publique : la date limite y revient, la relance reste à l'équipe.
		TrialLib::reopen(TrialLib::getById($eTrial['id']));

		$this->assertTrue(str_contains($this->renderPage($this->eUserStaff, $settings), $reminder), 'rouvert, l\'équipe relit sa relance');

		$html = $this->renderPage(new \user\User(), $pagePublic);
		$this->assertTrue(str_contains($html, '15/07/2026'), 'la page publique redonne la date limite');
		$this->assertFalse(str_contains($html, $reminder), 'mais ne dit jamais la relance');

	}

	/**
	 * L'équipe lit le vrai nom d'un participant dans tous les cas : la page de saisie et l'invitation le disent aussi à
	 * qui reste anonyme, et à tous sur un essai anonyme.
	 */
	public function testTeamReadsNames(): void {

		$eTrial = $this->createOpenTrial();
		$notice = ParticipantUi::getTeamNotice($eTrial);

		$this->assertTeamNotice($eTrial, $notice, 'nom affiché');

		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);
		$this->setUser($this->eUserMember);
		$fw = new \FailWatch();
		$eParticipant->build(['anonymous'], ['anonymous' => 1]);
		ParticipantLib::update($eParticipant, ['anonymous']);
		$this->assertTrue($fw->ok(), 'le participant reste anonyme, lu : '.json_encode($fw->get()));

		$this->assertTeamNotice($eTrial, $notice, 'participant anonyme');

		$eTrialAnonymous = $this->createAnonymousTrial();
		$this->assertTeamNotice($eTrialAnonymous, $notice, 'essai anonyme pour tous');

	}

	/**
	 * L'onglet « Résultats » ouvre l'essai privé clôturé d'un participant et reste proposé sur ses autres onglets. L'équipe, qui
	 * participe aussi, n'a que la synthèse.
	 */
	public function testResultsTab(): void {

		$eTrial = $this->createOpenTrial();
		$path = ltrim(TrialUi::url($eTrial), '/');

		foreach([$this->eUserMember, $this->eUserStaff] as $eUser) {
			ParticipantLib::start($this->getParticipant($eTrial, $eUser));
		}

		$this->assertEquals(['entry', 'varieties', 'criteria', 'settings'], $this->getTabs($eTrial, $this->eUserMember, $path), 'en cours, sa saisie d\'abord');

		TrialLib::close(TrialLib::getById($eTrial['id']));

		$this->assertEquals(['results', 'entry', 'varieties', 'criteria', 'settings'], $this->getTabs($eTrial, $this->eUserMember, $path), 'clôturé, les résultats d\'abord');
		$this->assertEquals(['results', 'entry', 'varieties', 'criteria', 'settings'], $this->getTabs($eTrial, $this->eUserMember, ltrim(TrialUi::url($eTrial, 'varieties'), '/')), 'l\'onglet reste sur les variétés');
		$this->assertEquals(['synthesis', 'entry', 'varieties', 'criteria', 'participants', 'settings'], $this->getTabs($eTrial, $this->eUserStaff, $path), 'l\'équipe garde les siens');

	}

	/** Les onglets de la page, dans l'ordre. L'adresse seule est celle des résultats comme de la synthèse, que le libellé distingue. */
	private function getTabs(Trial $eTrial, \user\User $eUser, string $path): array {

		// Les vues de la synthèse, à la suite des onglets, portent la même classe.
		$html = explode('<div class="util-stack">', $this->renderPage($eUser, $path))[0];

		preg_match_all('/<a href="([^"]*)" class="tab-item(?: selected)?">([^<]*)/', $html, $links, PREG_SET_ORDER);

		return array_map(fn(array $link) => match($link[1]) {
			TrialUi::url($eTrial) => (trim($link[2]) === s("Résultats")) ? 'results' : 'synthesis',
			TrialUi::url($eTrial, 'entry') => 'entry',
			TrialUi::url($eTrial, 'varieties') => 'varieties',
			TrialUi::url($eTrial, 'criteria') => 'criteria',
			TrialUi::url($eTrial, 'participants') => 'participants',
			TrialUi::url($eTrial, 'settings') => 'settings',
		}, $links);

	}

	/**
	 * La page de saisie et l'invitation disent qui lira les résultats : tout le monde sur un essai public, les participants
	 * sur un essai privé, qui n'a pas de page publique.
	 */
	public function testResultsNotice(): void {

		$eTrial = $this->createOpenTrial();

		$sentences = [
			'public' => s("Aucun nom n'est affiché sur la page publique de l'essai."),
			'private' => s("Après la clôture, les participants voient les moyennes calculées sur au moins {value} fermes. L'équipe peut aussi rendre l'essai public. Aucun nom n'est affiché.", 3),
		];

		$this->assertResultsNotice($eTrial, $sentences, 'private', 'essai privé');

		$this->setPublic($eTrial);
		$this->assertResultsNotice($eTrial, $sentences, 'public', 'essai public');

		// La saisie commencée ne garde que ce qui vaut pour chaque valeur à écrire, après les variétés.
		ParticipantLib::start($this->getParticipant($eTrial, $this->eUserMember));
		$html = $this->renderPage($this->eUserMember, ltrim(ParticipantUi::urlEntry($eTrial), '/'));
		$this->assertEquals([], array_filter($sentences, fn(string $sentence) => str_contains($html, $sentence)), 'commencée, elle ne redit pas ce que deviennent les résultats');
		$this->assertTrue(strpos($html, ParticipantUi::getTeamNotice($eTrial)) > strpos($html, 'id="trial-entry-footer"'), 'et dit après les variétés qui lit les valeurs');

		// Le participant reste anonyme : son nom d'emprunt ne parait que dans l'export, que l'essai soit public ou non.
		$this->setUser($this->eUserMember);
		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);
		$eParticipant->build(['anonymous'], ['anonymous' => 1]);
		ParticipantLib::update($eParticipant, ['anonymous']);

		$path = ltrim(ParticipantUi::urlEntry($eTrial), '/');
		$name = encode($this->getParticipant($eTrial, $this->eUserMember)->getName());

		$exported = s("Vous paraissez sous le nom de {value} dans le fichier exporté par l'équipe.", $name);

		foreach([1 => 'public', 0 => 'privé'] as $public => $case) {
			$this->update($eTrial, ['public' => $public]);
			$this->assertTrue(str_contains($this->renderPage($this->eUserMember, $path), $exported), 'anonyme sur un essai '.$case);
		}

		$export = new SynthesisUi()->getExport(SynthesisLib::getExport($eTrial));
		$this->assertTrue(in_array($name, array_merge(...$export), TRUE), 'le nom d\'emprunt est bien dans l\'export');

	}

	private function assertResultsNotice(Trial $eTrial, array $sentences, string $expected, string $case): void {

		foreach([
			'la page de saisie' => $this->renderPage($this->eUserMember, ltrim(ParticipantUi::urlEntry($eTrial), '/')),
			'l\'invitation' => $this->getInvitation($eTrial),
		] as $place => $text) {
			$this->assertEquals([$expected], array_keys(array_filter($sentences, fn(string $sentence) => str_contains($text, $sentence))), $case.' : '.$place);
		}

	}

	/** La phrase s'accorde avec le groupe, un réseau ou un groupe de producteurs. */
	public function testTeamNoticeByCommunity(): void {

		$notices = [];

		foreach([\structure\Structure::NETWORK, \structure\Structure::PRODUCER] as $communityType) {

			$notices[$communityType] = ParticipantUi::getTeamNotice(new Trial([
				'community' => new \structure\Structure([
					'type' => \structure\Structure::COMMUNITY,
					'communityType' => $communityType,
				]),
			]));

		}

		$this->assertTrue(str_contains($notices[\structure\Structure::NETWORK], 'réseau'), 'un réseau se dit réseau');
		$this->assertFalse(str_contains($notices[\structure\Structure::NETWORK], 'groupe'), 'et pas groupe');
		$this->assertTrue(str_contains($notices[\structure\Structure::PRODUCER], 'groupe'), 'un groupe se dit groupe');

	}

	/** L'invitation donne la date limite quand l'essai en a une, et n'en laisse pas la ligne vide sinon. */
	public function testInvitationDeadline(): void {

		$this->setClock('2026-06-01 10:00:00');

		$eTrial = $this->createOpenTrial();
		$label = s("À remplir avant le");

		$this->assertFalse(str_contains($this->getInvitation($eTrial), $label), 'sans date limite, l\'invitation n\'en parle pas');

		$this->setDeadline($eTrial, '2026-07-15');

		$invitation = $this->getInvitation($eTrial);
		$this->assertTrue(str_contains($invitation, $label), 'avec une date limite, elle la donne');
		$this->assertTrue(str_contains($invitation, '15/07/2026'), 'et c\'est la bonne');

	}

	/**
	 * Le texte modèle ne porte que des blancs que le navigateur remplit (`TrialForm.template()`) : la date limite, qui
	 * se saisit ailleurs et change ensuite, n'en est pas un.
	 */
	public function testDescriptionTemplate(): void {

		$this->setUser($this->eUserStaff);

		$template = new \ReflectionMethod(TrialUi::class, 'getDescriptionTemplate')->invoke(new TrialUi());

		preg_match_all('/{[a-z]+}/', $template, $matches);
		sort($matches[0]);

		$this->assertEquals(['{plant}', '{season}'], $matches[0], 'l\'espèce et la saison, rien d\'autre');

		// Le nom de l'essai remplit les mêmes blancs, dans `propose()` : la méthode du texte se lit seule.
		$script = strstr(file_get_contents(__DIR__.'/../static/js/trial.js'), 'static template(');
		$this->assertTrue($script !== FALSE, 'la méthode qui remplit le texte est dans le script');

		foreach($matches[0] as $blank) {
			$this->assertTrue(str_contains($script, '.replace(\''.$blank.'\''), 'le navigateur remplit '.$blank);
		}

	}

	/**
	 * Une question pas encore répondue se lit « Sans réponse », cochée d'avance ; « Aucun » y passait pour une réponse.
	 */
	public function testUnanswered(): void {

		$eTrial = $this->createOpenTrial([
			[['type' => Criterion::CHOICE_SINGLE, 'name' => 'Forme'], ['name' => ['Ronde', 'Allongée']]],
			[['type' => Criterion::BOOLEAN, 'name' => 'Résistance'], []],
		]);

		ParticipantLib::start($this->getParticipant($eTrial, $this->eUserMember));

		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);
		$eVariety = $this->getVariety($eTrial, 'Variété A');
		$path = ltrim(ParticipantUi::urlEntry($eTrial), '/');

		$answers = [
			'Forme' => ['choices', ($eCriterion = $this->getCriterion($eTrial, 'Forme')), [$eCriterion['cCriterionChoice']->first()['id']], 'Ronde'],
			'Résistance' => ['boolean', $this->getCriterion($eTrial, 'Résistance'), 0, s("non")],
		];

		foreach($answers as $name => [$property, $eCriterion, $answer, $label]) {

			$field = $property.'['.Value::getIndex($eVariety, $eCriterion).']'.($property === 'choices' ? '[]' : '');

			$this->assertEquals(s("Sans réponse"), $this->getChecked($this->renderPage($this->eUserMember, $path), $field), $name.' : la question attend sa réponse');

			$this->setUser($this->eUserMember);
			$fw = $this->save($eParticipant, $eVariety, new \Collection([$eCriterion['id'] => $eCriterion]), [$property => [Value::getIndex($eVariety, $eCriterion) => $answer]]);
			$this->assertTrue($fw->ok(), $name.' répondu, lu : '.json_encode($fw->get()));

			$this->assertEquals($label, $this->getChecked($this->renderPage($this->eUserMember, $path), $field), $name.' : la réponse donnée est cochée');

		}

	}

	/**
	 * Un champ quitté s'enregistre sans rien dire ; « Sauvegarder » reçoit une réponse, et une valeur refusée un refus,
	 * jamais l'annonce que la saisie est enregistrée.
	 */
	public function testSubmittedAnswers(): void {

		$eTrial = $this->createOpenTrial([
			[['type' => Criterion::NUMBER, 'name' => 'Poids moyen', 'unit' => 'g'], []],
		]);

		ParticipantLib::start($this->getParticipant($eTrial, $this->eUserMember));

		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);
		$eVariety = $this->getVariety($eTrial, 'Variété A');
		$eCriterion = $this->getCriterion($eTrial, 'Poids moyen');
		$index = Value::getIndex($eVariety, $eCriterion);

		$post = [
			'participant' => $eParticipant['id'],
			'variety' => $eVariety['id'],
			'criteria' => [$eCriterion['id']],
			'number' => [$index => '120'],
		];

		$this->assertEquals([], $this->getSuccess('doSave', $this->post($this->eUserMember, 'trial/value:doSave', $post)), 'un champ quitté s\'enregistre sans rien dire');
		$this->assertEquals(120.0, (float)$this->getValue($eParticipant, $eVariety, $eCriterion)['number'], 'et il est enregistré');

		$post['number'] = [$index => '130'];
		$this->assertEquals([AlertUi::getSuccess('Value::saved')], $this->getSuccess('doSave', $this->post($this->eUserMember, 'trial/value:doSave', $post + ['submitted' => '1'])), 'le bouton reçoit une réponse');
		$this->assertEquals(130.0, (float)$this->getValue($eParticipant, $eVariety, $eCriterion)['number']);

		$post['number'] = [$index => '9999999999'];
		$fw = new \FailWatch();
		$action = $this->post($this->eUserMember, 'trial/value:doSave', $post + ['submitted' => '1']);
		$this->assertTrue($action instanceof \FailAction, 'une valeur hors des bornes est refusée, lu : '.get_class($action));
		$this->assertTrue($fw->has('Value::number.max'), 'par le refus du nombre');
		$this->assertEquals(130.0, (float)$this->getValue($eParticipant, $eVariety, $eCriterion)['number'], 'et l\'ancienne reste');

		$post['number'] = [$index => '140'];
		$this->assertEquals([AlertUi::getSuccess('Value::corrected')], $this->getSuccess('doCorrect', $this->post($this->eUserStaff, 'trial/value:doCorrect', $post + ['submitted' => '1'])), 'l\'équipe corrige, et le lit');

		foreach(['Value::saved', 'Value::corrected'] as $fqn) {
			$this->assertTrue(AlertUi::getSuccess($fqn) !== NULL, $fqn.' a son message');
		}

	}

	/**
	 * L'essai se clôture, le participant est retiré ou le groupe désactive ses essais pendant que l'écran de saisie est
	 * ouvert : la valeur est refusée par sa raison, et rien ne s'écrit. Un droit absent reste une erreur.
	 */
	public function testRefusedMeanwhile(): void {

		$eTrial = $this->createOpenTrial([
			[['type' => Criterion::NUMBER, 'name' => 'Poids moyen', 'unit' => 'g'], []],
		]);

		$eParticipant = $this->getParticipantStarted($eTrial, $this->eUserMember);
		$eVariety = $this->getVariety($eTrial, 'Variété A');
		$eCriterion = $this->getCriterion($eTrial, 'Poids moyen');
		$index = Value::getIndex($eVariety, $eCriterion);

		$post = [
			'participant' => $eParticipant['id'],
			'variety' => $eVariety['id'],
			'criteria' => [$eCriterion['id']],
			'number' => [$index => '120'],
		];

		TrialLib::close(TrialLib::getById($eTrial['id']));

		$this->assertRefused('Value::trial.closed', $this->post($this->eUserMember, 'trial/value:doSave', $post), 'la saisie d\'un essai clôturé entre-temps');
		$this->assertTrue($this->getValue($eParticipant, $eVariety, $eCriterion)->empty(), 'et rien n\'est écrit');
		$this->assertTrue($this->post($this->eUserStaff, 'trial/value:doCorrect', $post) instanceof \ViewAction, 'l\'équipe, elle, corrige encore');

		TrialLib::reopen(TrialLib::getById($eTrial['id']));
		$post['number'] = [$index => '130'];

		$this->assertTrue($this->post($this->eUserStaff, 'trial/value:doSave', $post) instanceof \NotAllowedAction, 'la saisie d\'un autre participant reste une erreur de droit');
		$this->assertTrue($this->post($this->eUserMember, 'trial/value:doCorrect', $post) instanceof \NotAllowedAction, 'corriger sans être de l\'équipe aussi');
		$this->assertTrue($this->post($this->eUserMember, 'trial/value:doSave', $post) instanceof \ViewAction, 'l\'essai rouvert, la même saisie passe');
		$this->assertEquals(130.0, (float)$this->getValue($eParticipant, $eVariety, $eCriterion)['number']);

		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasCommunityTrial', FALSE);
		$post['number'] = [$index => '140'];

		$this->assertRefused('Value::trial.closed', $this->post($this->eUserMember, 'trial/value:doSave', $post), 'la saisie, les essais désactivés entre-temps');
		$this->assertRefused('Value::trial.closed', $this->post($this->eUserStaff, 'trial/value:doCorrect', $post), 'la correction, les essais désactivés entre-temps');
		$this->assertEquals(130.0, (float)$this->getValue($eParticipant, $eVariety, $eCriterion)['number'], 'et l\'ancienne valeur reste');

		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasCommunityTrial', TRUE);
		ParticipantLib::delete($this->getParticipant($eTrial, $this->eUserMember));

		$this->assertRefused('Value::participant.left', $this->post($this->eUserMember, 'trial/value:doSave', $post), 'la saisie de la personne retirée entre-temps');
		$this->assertRefused('Value::participant.deleted', $this->post($this->eUserStaff, 'trial/value:doCorrect', $post), 'la correction d\'un participant parti entre-temps');
		$this->assertEquals(0, Value::model()->whereParticipant($eParticipant)->count(), 'aucune valeur sans participant');

	}

	/**
	 * Une personne partie du réseau pendant que la liste était ouverte n'est pas inscrite, et la phrase nomme le réseau.
	 */
	public function testMemberGoneIsRefusedInTheWordsOfTheNetwork(): void {

		$eTrial = $this->createOpenTrial();
		$count = Participant::model()->whereTrial($eTrial)->count();

		$action = $this->post($this->eUserStaff, 'trial/participant:doCreateCollection', ['trial' => $eTrial['id'], 'users' => ['999999999']]);

		$this->assertRefused('Participant::user.candidate', $action, 'l\'inscription d\'une personne qui n\'est plus membre');
		$this->assertEquals('Une des personnes cochées n\'est plus membre du réseau. Rechargez la liste.', $action->getFailWatch()->format()[0][1]);
		$this->assertEquals($count, Participant::model()->whereTrial($eTrial)->count(), 'aucun participant de plus');

	}

	/**
	 * Un champ quitté ne demande rien : la personne croit sa valeur enregistrée tant que l'écran ne dit pas le contraire.
	 * Le refus et la réponse illisible se disent donc aussi sans clic sur « Sauvegarder », et ce qu'elle a écrit reste.
	 */
	public function testUnsavedFieldIsSaid(): void {

		$eTrial = $this->createOpenTrial([
			[['type' => Criterion::NUMBER, 'name' => 'Poids moyen', 'unit' => 'g'], []],
		]);

		ParticipantLib::start($this->getParticipant($eTrial, $this->eUserMember));

		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);
		$eCriterion = $this->getCriterion($eTrial, 'Poids moyen');

		$this->setUser($this->eUserMember);

		[$cVariety, $cCriterion] = ParticipantLib::prepareEntry($eParticipant);
		$eVariety = $cVariety->first();
		$card = new ValueUi()->getVariety($eParticipant, $eVariety, $cCriterion, corrected: FALSE, open: TRUE);

		$this->assertEquals(
			[
				['/trial/value:doSave', '/trial/value:doSave', '/trial/value:doSave'],
				[AlertUi::getError('Value::trial.closed', []), 'La panne.', 'La panne.'],
				'150',
			],
			$this->playFailure(
				['production/trial/static/js/entry.js'],
				$card,
				'
					const field = get(`[name="number['.Value::getIndex($eVariety, $eCriterion).']"]`);

					type(field, "150");
					leave(field);
					await refuse(0, "closed");

					leave(field);
					await breakDown(1);

					leave(field);
					await cut(2);

					return [requests.map(({url}) => url), shown, field.value];
				',
				['closed' => 'trial\Value::trial.closed']
			),
			'un champ quitté, refusé puis en panne'
		);

	}

	/**
	 * La tête d'un essai en préparation suit ses variétés et ses participants : « Démarrer » ne s'ouvre que s'il a de
	 * quoi démarrer, elle dit sinon ce qui manque, et la suppression compte ce qu'elle emporte, sans recharger la page.
	 */
	public function testHeaderFollowsComposition(): void {

		$eTrial = $this->createTrial();
		$criteria = CriterionLib::getByTrial($eTrial)->count();
		$this->assertTrue($criteria > 1, 'l\'essai neuf porte ses critères');

		$path = ltrim(TrialUi::url($eTrial, 'varieties'), '/');

		$html = $this->renderPage($this->eUserStaff, $path);
		$this->assertEquals(1, substr_count($html, 'id="trial-start"'), 'sans variété, la place de « Démarrer » est gardée');
		$this->assertFalse(str_contains($html, 'trial:doStart"'), 'mais il ne se démarre pas');
		$this->assertTrue(str_contains($this->getText($html, 'trial-start-missing'), 'une variété et invitez au moins un participant'), 'et la page dit les deux choses qui manquent');

		$head = $this->getHead('variety', 'doCreate', $this->post($this->eUserStaff, 'trial/variety:doCreate', ['trial' => $eTrial['id'], 'name' => 'Variété A']));
		$this->assertFalse(str_contains($head['#trial-start'], 'trial:doStart"'), 'une variété ajoutée, il ne se démarre pas sans participant');
		$this->assertTrue(str_starts_with($this->getText($head['#trial-start-missing'], 'trial-start-missing'), 'Invitez'), 'et la tête ne demande plus qu\'un participant');
		$this->assertTrue(str_contains($head['#trial-delete'], p("{value} variété", "{value} variétés", 1).' et '.p("{value} critère", "{value} critères", $criteria)), 'et sa suppression en compte une');

		$eCriterion = CriterionLib::getByTrial($eTrial)->find(fn(Criterion $e) => $e['overall'] === FALSE)->first();
		$head = $this->getHead('criterion', 'doDelete', $this->post($this->eUserStaff, 'trial/criterion:doDelete', ['id' => $eCriterion['id']]));
		$this->assertTrue(str_contains($head['#trial-delete'], p("{value} critère", "{value} critères", $criteria - 1)), 'un critère retiré se décompte');

		$this->invite($eTrial, [$this->eUserMember]);
		$html = $this->renderPage($this->eUserStaff, $path);
		$this->assertTrue(str_contains($html, 'trial:doStart"'), 'un participant ajouté, il se démarre');
		$this->assertEquals('', $this->getText($html, 'trial-start-missing'), 'et rien ne manque plus');

		$head = $this->getHead('variety', 'doDelete', $this->post($this->eUserStaff, 'trial/variety:doDelete', ['id' => $this->getVariety($eTrial, 'Variété A')['id']]));
		$this->assertFalse(str_contains($head['#trial-start'], 'trial:doStart"'), 'la dernière variété retirée, il ne se démarre plus');
		$this->assertTrue(str_starts_with($this->getText($head['#trial-start-missing'], 'trial-start-missing'), 'Ajoutez'), 'et la tête demande une variété');

	}

	/**
	 * La liste des essais compte les participants d'un essai en préparation, que personne n'a encore invités.
	 */
	public function testListCountsTheParticipants(): void {

		$eTrial = $this->createTrial();
		$expected = [
			s("Aucun participant invité"),
			p("{value} participant, invitation prévue au démarrage", "{value} participants, invitation prévue au démarrage", 1),
			p("{value} participant, invitation prévue au démarrage", "{value} participants, invitation prévue au démarrage", 2),
		];

		foreach([[], [$this->eUserMember], [$this->eUserStaff]] as $position => $users) {

			if($users !== []) {
				$this->assertTrue($this->invite($eTrial, $users)->ok());
			}

			$html = $this->renderPage($this->eUserStaff, 'groupe/'.$this->eStructureA['id'].'/essais');
			$band = explode('</a>', explode('href="'.TrialUi::url($eTrial).'"', $html, 2)[1] ?? '', 2)[0];

			$this->assertEquals([$position], array_keys(array_filter($expected, fn(string $text) => str_contains($band, $text))), 'sa carte dit '.$expected[$position]);

		}

	}

	/**
	 * La liste des participants garde la date de la dernière relance de qui n'a pas terminé, et de lui seul.
	 */
	public function testListDatesTheReminder(): void {

		$this->setClock('2026-06-10 09:00:00');

		$eTrial = $this->createOpenTrial();
		$path = ltrim(TrialUi::url($eTrial, 'participants'), '/');
		$this->assertFalse(str_contains($this->renderPage($this->eUserStaff, $path), 'Relancé'), 'personne n\'a été relancé');

		$this->assertEquals(2, $this->remind($eTrial), 'la relance part aux deux');
		$this->assertEquals(2, substr_count($this->renderPage($this->eUserStaff, $path), s("Relancé le {value}", '10/06')), 'chacun porte sa date');

		$this->setClock('2026-06-12 09:00:00');
		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);
		ParticipantLib::start($eParticipant);
		ParticipantLib::finish($this->getParticipant($eTrial, $this->eUserMember));

		$this->assertEquals(1, $this->remind($eTrial), 'la seconde relance ne part qu\'à celui qui n\'a pas terminé');

		$html = $this->renderPage($this->eUserStaff, $path);
		$this->assertEquals(1, substr_count($html, s("Relancé le {value}", '12/06')), 'sa date suit la dernière relance');
		$this->assertFalse(str_contains($html, s("Relancé le {value}", '10/06')), 'et qui a terminé n\'en porte plus');

	}

	/** Un essai lancé ne se supprime plus : son menu ne le propose pas, et retirer un critère n'y cherche rien à redessiner. */
	public function testStartedHasNoDelete(): void {

		$eTrialDraft = $this->createTrial();
		$this->assertTrue(str_contains($this->renderPage($this->eUserStaff, ltrim(TrialUi::url($eTrialDraft), '/')), 'trial:doDelete"'), 'en préparation, il se supprime');

		$eTrial = $this->createOpenTrial();
		$this->assertFalse(str_contains($this->renderPage($this->eUserStaff, ltrim(TrialUi::url($eTrial), '/')), 'trial:doDelete"'), 'lancé, il ne se supprime plus');

		$eCriterion = CriterionLib::getByTrial($eTrial)->find(fn(Criterion $e) => $e['overall'] === FALSE)->first();
		$this->assertEquals([], $this->getHead('criterion', 'doDelete', $this->post($this->eUserStaff, 'trial/criterion:doDelete', ['id' => $eCriterion['id']])), 'sa tête ne se redessine pas');

	}

	/** Le nom du réseau, en tête de la page publique d'un essai, mène au réseau et non à ses formations, qu'il n'a pas toujours. */
	public function testPublicBanner(): void {

		$this->setClock('2026-06-30 18:00:00');

		$eTrial = $this->createOpenTrial();
		$this->setPublic($eTrial);
		TrialLib::close(TrialLib::getById($eTrial['id']));

		$eCommunity = \structure\CommunityLib::getByStructure($this->eStructureA);
		$html = $this->renderPage(new \user\User(), 'reseau/'.$eCommunity['fqn'].'/essais/'.$eTrial['id']);

		$this->assertTrue(str_contains($html, '<a href="'.\structure\CommunityUi::url($eCommunity).'" class="community-header-switch">'), 'le bandeau mène à la page du réseau');

		$banner = new \learning\DatePublicUi(\structure\StructureLib::getById($this->eStructureA['id']), $eCommunity, embed: FALSE)->getBanner('Formations');
		$this->assertTrue(str_contains($banner, '<a href="'.\learning\DatePublicUi::urlList($eCommunity).'" class="community-header-switch">'), 'celui d\'une formation mène toujours à la liste des formations');

	}

	/** Le texte du lien vers la saisie de `$eUser`, sur la liste puis sur la fiche ; `NULL` quand aucun n'y mène. */
	private function assertRefused(string $expected, \Throwable $action, string $case): void {

		if($this->assertTrue($action instanceof \FailAction, $case.' est refusée par une phrase, lu : '.get_class($action))) {
			$this->assertEquals([$expected], array_column($action->getFailWatch()->get(), 1), $case.' : la raison');
		}

		$this->assertTrue(AlertUi::getError($expected, []) !== NULL, $expected.' a son message');

	}

	private function assertDoor(Trial $eTrial, \user\User $eUser, ?string $expected, string $case): void {

		$this->assertEquals($expected, $this->getDoor($this->renderPage($eUser, 'groupe/'.$this->eStructureA['id'].'/essais'), $eTrial), 'sur la liste, '.$case);
		$this->assertEquals($expected === NULL ? NULL : s("Ma saisie"), $this->getDoor($this->renderPage($eUser, ltrim(TrialUi::url($eTrial), '/')), $eTrial), 'sur la fiche, '.$case);

	}

	private function getDoor(string $html, Trial $eTrial): ?string {

		$this->assertTrue(str_contains($html, encode($eTrial['name'])), 'la page montre l\'essai');

		return (preg_match('/<a href="'.preg_quote(ParticipantUi::urlEntry($eTrial), '/').'"[^>]*>([^<]*)<\/a>/', $html, $match) === 1) ? $match[1] : NULL;

	}

	/** `$readers` : qui la confirmation annonce comme lecteurs des résultats, `public`, `participants` ou personne. */
	private function assertCloseConfirm(Trial $eTrial, ?string $unfinished, ?string $readers, string $case): void {

		$html = $this->renderPage($this->eUserStaff, ltrim(TrialUi::url($eTrial), '/'));

		$found = preg_match('/data-ajax="\/trial\/trial:doClose"[^>]*data-confirm="([^"]*)"/', $html, $match);
		$this->assertEquals(1, $found, $case.' : l\'essai se clôture');

		$confirm = html_entity_decode($match[1] ?? '', ENT_QUOTES);

		if($unfinished === NULL) {
			$this->assertFalse(str_contains($confirm, s("terminé")), $case.' : personne n\'est en retard, lu : '.$confirm);
		} else {
			$this->assertTrue(str_contains($confirm, $unfinished), $case.' : les saisies en attente sont comptées, lu : '.$confirm);
		}

		foreach([
			'public' => s("Les résultats deviennent publics, sans le nom des participants."),
			'participants' => s("Les participants verront les moyennes calculées sur au moins {value} fermes, sans aucun nom.", 3),
		] as $candidate => $sentence) {
			$this->assertEquals($readers === $candidate, str_contains($confirm, $sentence), $case.' : '.$candidate.', lu : '.$confirm);
		}

	}

	private function assertTeamNotice(Trial $eTrial, string $notice, string $case): void {

		// La phrase porte une apostrophe, que ni la page ni l'e-mail n'échappent.
		$this->assertTrue(str_contains($this->renderPage($this->eUserMember, ltrim(ParticipantUi::urlEntry($eTrial), '/')), $notice), $case.' : la page de saisie dit que l\'équipe voit le nom');
		$this->assertTrue(str_contains($this->getInvitation($eTrial), $notice), $case.' : l\'invitation aussi');

	}

	/** L'invitation du membre, telle que l'envoi la compose, sans rien envoyer. */
	private function getInvitation(Trial $eTrial): string {

		$eParticipant = ParticipantLib::getToInvite()->find(fn(Participant $e) => (
			$e['trial']->is($eTrial) and
			$e['user']->is($this->eUserMember)
		))->first();

		return implode("\n", array_filter(new MailUi()->getInvitation($eParticipant, $eParticipant['trial']['createdBy']), is_string(...)));

	}

	private function createAnonymousTrial(): Trial {

		$this->setUser($this->eUserStaff);

		return $this->createOpenTrial(anonymous: TRUE);

	}

	private function setPublic(Trial $eTrial): void {
		$this->update($eTrial, ['public' => 1]);
	}

	private function setDeadline(Trial $eTrial, string $deadline): void {
		$this->update($eTrial, ['reminder' => 1, 'deadline' => $deadline, 'reminderDays' => 7]);
	}

	private function update(Trial $eTrial, array $input): void {

		$this->setUser($this->eUserStaff);

		$fw = new \FailWatch();

		$eTrial = TrialLib::getById($eTrial['id']);
		$eTrial->build(array_keys($input), $input);
		TrialLib::update($eTrial, array_keys($input));

		$this->assertTrue($fw->ok(), 'essai réglé, lu : '.json_encode($fw->get()));

	}

	/** Le libellé du bouton radio coché d'une question. */
	private function getChecked(string $html, string $field): ?string {

		$group = strpos($html, 'data-field="'.$field.'"');

		if($this->assertTrue($group !== FALSE, 'la question '.$field.' est à l\'écran') === FALSE) {
			return NULL;
		}

		return (preg_match('/<input[^>]*checked="checked"[^>]*>\s*<(?:div|span)>([^<]*)</', substr($html, $group), $match) === 1) ? $match[1] : NULL;

	}

	/** Les messages de réussite d'une réponse de `view/value.v.php`. */
	private function getSuccess(string $name, \Throwable $action): array {

		$success = [];

		foreach($this->getInstructions('trial/value', $name, $action) as [$selector, $method, $arguments]) {
			if($method === 'success') {
				$success[] = $arguments[0];
			}
		}

		return $success;

	}

	/** La relance de l'équipe, à tous ceux qui n'ont pas terminé. Rend le nombre d'e-mails partis. */
	private function remind(Trial $eTrial): int {

		$eTrial = TrialLib::getById($eTrial['id']);

		$fw = new \FailWatch();
		$eTrial->build(TrialLib::getPropertiesRemind(), ['reminderSubject' => 'Objet', 'reminderMessage' => 'Message']);
		$this->assertTrue($fw->ok(), 'le message de la relance est accepté');

		return TrialLib::remind($eTrial, ParticipantLib::getToRemind($eTrial));

	}

	/** Le texte de l'élément `$id`, vide s'il ne dit rien. Un élément absent est un échec. */
	private function getText(string $html, string $id): string {

		$this->assertEquals(1, preg_match('#<span id="'.$id.'"[^>]*>(.*?)</span>#s', $html, $match), 'la page porte « '.$id.' »');

		return html_entity_decode($match[1] ?? '', ENT_QUOTES);

	}

	/** Ce que la réponse redessine de la tête de l'essai, par sélecteur. */
	private function getHead(string $view, string $name, \Throwable $action): array {

		$head = [];

		foreach($this->getInstructions('trial/'.$view, $name, $action) as [$selector, $method, $arguments]) {
			if(in_array($selector, ['#trial-start', '#trial-start-missing', '#trial-delete'], TRUE)) {
				$head[$selector] = html_entity_decode($arguments[0], ENT_QUOTES);
			}
		}

		return $head;

	}

	private function getInstructions(string $request, string $name, \Throwable $action): array {

		if($this->assertTrue($action instanceof \ViewAction, $request.':'.$name.' rend sa vue, lu : '.get_class($action).' '.$action->getMessage()) === FALSE) {
			return [];
		}

		$view = $this->getView($request, $name);
		$template = new \AjaxTemplate();
		$template->setData(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action));

		new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $template->getData(), $template);

		$instructions = [];

		foreach($template->formatInstructions() as $export) {

			[$selector, $calls] = ($export[0] === 'js') ? ['js', $export[1]] : [$export[1], $export[2]];

			foreach($calls as $call) {
				$instructions[] = [$selector, $call[0], $call[1] ?? []];
			}

		}

		return $instructions;

	}

	/** Le HTML de la page ouverte par `$eUser` : sa tête, ses onglets et son contenu, sans le gabarit du site. */
	private function renderPage(\user\User $eUser, string $path): string {

		$action = $this->run($eUser, 'GET', fn() => \Route::getCompatiblePages($path), []);

		if($this->assertTrue($action instanceof \ViewAction, $path.' s\'ouvre, lu : '.get_class($action)) === FALSE) {
			return '';
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		if(str_starts_with($path, 'reseau/')) {
			[$request, $name] = ['trial/public', '/reseau/{fqn}/essais/{trial@int}'];
		} else if(str_ends_with($path, '/essais')) {
			[$request, $name] = ['trial/trial', '/groupe/{id}/essais'];
		} else {
			[$request, $name] = ['trial/trial', '/groupe/{id}/essais/{trial@int}'];
		}

		$view = $this->getView($request, $name);
		// Les pages du groupe prennent une interface, que `View::getTemplate()` ne sait pas instancier.
		$template = new \ReflectionClass(($request === 'trial/trial') ? \CommunityTemplate::class : \BaseTemplate::class)->newInstanceWithoutConstructor();

		$this->setUser($eUser);
		ob_start();

		try {
			new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
		} finally {
			$html = ob_get_clean();
			$this->setUser($this->eUserStaff);
		}

		return ($template->header ?? '').($template->mainTitle ?? '').($template->mainTabs ?? '').$html;

	}

	/** Le geste de `$eUser` par sa route, comme le navigateur l'envoie. Ce que la page lève. */
	private function post(\user\User $eUser, string $page, array $post): \Throwable {
		return $this->run($eUser, 'POST', fn() => new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, $page), $post);
	}

	private function run(\user\User $eUser, string $method, \Closure $getPages, array $post): \Throwable {

		$this->setUser($eUser);

		// `ConnectionLib::checkLogged()` lit la constante, que seule une requête HTTP pose.
		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, $method);

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [[], $post, $post];

		$data = new \stdClass();
		$data->eUserOnline = $eUser;

		try {
			\Page::execute($getPages(), $data);
		} catch(\Throwable $e) {
			return $e;
		} finally {

			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
			$this->setUser($this->eUserStaff);

		}

		return new \LogicException('la page n\'a rien levé');

	}

}
?>
