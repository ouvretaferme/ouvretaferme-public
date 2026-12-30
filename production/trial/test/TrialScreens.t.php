<?php
namespace trial;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les écrans d'un essai hors de ses résultats, selon qui les lit : la liste, ses réglages, et l'invitation, qui arrive remplie
 * et s'envoie telle quelle. Joué par les routes.
 *
 * Lancement : dev/test package=trial file=TrialScreens
 */
class TrialScreensTest extends ResultsDecorTest {

	use \structure\PageReplayFixture;

	/** Ce que la page a préparé, le compte `$eUser` resté connecté pour le rendu. */
	private function open(string $url, \user\User $eUser, array $input = []): \stdClass {

		$data = new \stdClass();
		$action = $this->replayPage($url, NULL, 'GET', $eUser, $input, data: $data);

		if($action instanceof \ViewAction === FALSE) {
			throw new \Exception($url.' ne s\'ouvre pas, lu : '.$this->describeThrown($action));
		}

		$this->setUser($eUser);

		return $data;

	}

	private function getDocument(string $html): \Dom\HTMLDocument {
		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR);
	}

	/**
	 * Les essais où l'on saisit d'abord, puis ceux que l'équipe prépare et que les autres ne voient pas, puis les clôturés. La
	 * carte d'un essai en cours dit à l'équipe combien ont terminé, aux autres combien participent.
	 */
	public function testList(): void {

		$eTrialClosed = $this->openTrial(1);
		$this->close($eTrialClosed);

		$eTrialDraft = $this->createTrial();

		$eTrialOpen = $this->openTrial(3);
		ParticipantLib::finish($this->getParticipant($eTrialOpen, $this->users[0]));

		$ids = [$eTrialClosed['id'], $eTrialDraft['id'], $eTrialOpen['id']];

		$read = function(\user\User $eUser) use($ids): array {

			$data = $this->open(TrialUi::urlCommunity($this->eStructureA), $eUser);
			$html = new TrialUi()->getList($data->eStructure, $data->cTrial, $data->trialEnabled, $data->canCreate, $data->cParticipantOnline);

			$cards = [];

			foreach($this->getDocument($html)->querySelectorAll('a.util-deck') as $card) {

				$id = (int)basename($card->getAttribute('href'));

				if(in_array($id, $ids, TRUE)) {
					$cards[$id] = $card->textContent;
				}

			}

			return $cards;

		};

		$finished = p("{value} saisie terminée sur {total}", "{value} saisies terminées sur {total}", 1, ['total' => 3]);
		$participants = p("{value} participant", "{value} participants", 3);

		$cards = $read($this->eUserStaff);
		$this->assertEquals([$eTrialOpen['id'], $eTrialDraft['id'], $eTrialClosed['id']], array_keys($cards), 'l\'équipe');
		$this->assertEquals([TRUE, FALSE], [str_contains($cards[$eTrialOpen['id']], $finished), str_contains($cards[$eTrialOpen['id']], $participants)], 'la carte de l\'équipe');

		$cards = $read($this->eUserMember);
		$this->assertEquals([$eTrialOpen['id'], $eTrialClosed['id']], array_keys($cards), 'un membre');
		$this->assertEquals([FALSE, TRUE], [str_contains($cards[$eTrialOpen['id']], $finished), str_contains($cards[$eTrialOpen['id']], $participants)], 'la carte d\'un membre');

		$this->setUser($this->eUserStaff);

	}

	/** Un essai que toutes les fermes ont refusé n'a aucune saisie à compter : sa carte le dit, à l'équipe comme aux autres. */
	public function testRefusedTrialInTheList(): void {

		$eTrial = $this->createTrial();
		$this->createVariety($eTrial, 'Variété A');
		$this->assertTrue($this->invite($eTrial, [$this->users[0]])->ok(), 'ferme invitée');
		TrialLib::start(TrialLib::getById($eTrial['id']));
		ParticipantLib::decline($this->getParticipant($eTrial, $this->users[0]));

		foreach(['l\'équipe' => [$this->eUserStaff, TRUE], 'un membre' => [$this->eUserMember, FALSE]] as $case => [$eUser, $forTeam]) {

			$data = $this->open(TrialUi::urlCommunity($this->eStructureA), $eUser);
			$eTrialRead = $data->cTrial->find(fn(Trial $e) => $e->is($eTrial), limit: 1);

			$this->assertEquals(0, $eTrialRead['participants'], $case.' : aucun participant ne reste');

			$text = $this->getDocument(new TrialUi()->getDeck($eTrialRead, forTeam: $forTeam))->body->textContent;
			$this->assertEquals([TRUE, FALSE], [str_contains($text, s("Aucun participant")), str_contains($text, p("{value} participant", "{value} participants", 0))], $case.', lu : '.$text);

		}

		$this->setUser($this->eUserStaff);

	}

	/** Qui a quitté le groupe garde sa saisie hors des onglets de l'essai : la page demande elle-même la feuille qui la met en forme. */
	public function testEntryAsksForItsSheet(): void {

		$eTrial = $this->openTrial(1);

		$property = new \ReflectionProperty(\Asset::class, 'css');
		$before = $property->getValue();
		$property->setValue(NULL, []);

		try {
			new ParticipantUi()->getEntryHeader($this->getParticipant($eTrial, $this->users[0]));
			$assets = json_encode(\Asset::getCss(), JSON_UNESCAPED_SLASHES);
		} finally {
			$property->setValue(NULL, $before);
		}

		$this->assertTrue(str_contains($assets, 'trial.css'), 'la feuille des essais, lu : '.$assets);

	}

	/** Ce que la page des réglages passe à l'écran, lue par l'équipe. */
	private function getSettingsArguments(Trial $eTrial): array {

		$data = $this->open(TrialUi::url($eTrial, 'settings'), $this->eUserStaff);

		return [$data->eTrial, $data->cFunder, $data->eCommunity, $data->eUserAuthor];

	}

	/** Les réglages portent tout ce que la création a demandé. La page publique, sa description et ses financeurs ne se disent qu'à l'équipe. */
	public function testSettings(): void {

		$eTrial = $this->openTrial(1);

		$fw = new \FailWatch();

		$eTrial->build(['presentation', 'public', 'description'], ['presentation' => '<p>Six variétés comparées</p>', 'public' => 1, 'description' => '<p>Notez avant la fin septembre</p>']);
		TrialLib::update($eTrial, ['presentation', 'public', 'description']);

		$eFunder = new Funder(['trial' => TrialLib::getById($eTrial['id'])]);
		$eFunder->build(FunderLib::getPropertiesCreate(), ['name' => 'Fondation & Co']);
		FunderLib::create($eFunder);

		$this->assertTrue($fw->ok(), 'essai réglé, lu : '.json_encode($fw->get()));

		$url = TrialPublicUi::url(\structure\CommunityLib::getByStructure($this->eStructureA), $eTrial);

		$author = s("La page publique, la description et les financeurs ne sont modifiables que par {value}, qui a créé l'essai.", $this->eUserStaff->getName());

		$read = function(\user\User $eUser) use($eTrial, $url, $author): array {

			$data = $this->open(TrialUi::url($eTrial, 'settings'), $eUser);
			$document = $this->getDocument(new TrialUi()->getSettings($data->eTrial, $data->cFunder, $data->eCommunity, $data->eUserAuthor));

			return [
				...array_map(fn(string $text) => str_contains($document->body->textContent, $text), ['Six variétés comparées', 'Fondation & Co', 'Notez avant la fin septembre', s("Page publique")]),
				count($document->querySelectorAll('a[href="'.$url.'"]')),
				count($document->querySelectorAll('a[href^="/trial/trial:update"]')),
				str_contains($document->body->textContent, $author),
			];

		};

		$this->assertEquals([TRUE, TRUE, TRUE, TRUE, 0, 1, FALSE], $read($this->eUserStaff), 'l\'équipe, la page publique encore fermée');
		$this->assertEquals([FALSE, FALSE, TRUE, FALSE, 0, 0, FALSE], $read($this->eUserMember), 'un membre');

		$this->setUser($this->eUserStaff);
		$this->close($eTrial);

		$this->assertEquals(1, $read($this->eUserStaff)[4], 'clôturé, le lien de la page publique');
		$this->assertEquals([FALSE, FALSE, TRUE, FALSE, 0, 0, FALSE], $read($this->eUserMember), 'qu\'un membre ne lit toujours pas ici');

		// Un essai garde son auteur : le décor en change, pour lire la page sous le compte d'un autre de l'équipe.
		Trial::model()->update($eTrial, ['createdBy' => $this->eUserMember]);
		$author = s("La page publique, la description et les financeurs ne sont modifiables que par {value}, qui a créé l'essai.", $this->eUserMember->getName());

		$this->assertFalse(str_contains(new TrialUi()->getSettings(...$this->getSettingsArguments($eTrial)), $author), 'hors de l\'équipe, l\'auteur ne les modifie plus');

		// Le rôle s'écrit sans build() : le décor change celui de l'auteur, sans passer par l'écran de l'équipe.
		\structure\Member::model()->update(\structure\MemberLib::getByUserAndStructure($this->eUserMember, $this->eStructureA), ['role' => \structure\RoleLib::getOne($this->eStructureA, 'admin')]);

		$this->assertTrue(str_contains(new TrialUi()->getSettings(...$this->getSettingsArguments($eTrial)), $author), 'le reste de l\'équipe lit qui les modifie');

		$this->setUser($this->eUserStaff);

	}

	/**
	 * L'invitation s'envoie telle qu'elle arrive : son message s'écrit avec l'espèce et la saison, sans date limite ni relance.
	 * « Modifier l'essai » ne remplit rien : un message effacé le reste.
	 */
	public function testInvitationSentAsIs(): void {

		$eTrial = $this->createTrial();

		$data = $this->open('/trial/trial:invitation', $this->eUserStaff, ['id' => (string)$eTrial['id']]);
		$input = $this->getInput(new TrialUi()->invitation($data->e, $data->properties, $data->cFunder)->body, 'doUpdateInvitation');

		$this->assertEquals([(string)$eTrial['id'], '', '0'], [$input['id'], $input['deadline'], $input['reminder']], 'ni date limite ni relance dans l\'envoi');

		$this->send($input);

		$eTrialSent = TrialLib::getById($eTrial['id']);
		$message = strip_tags((string)$eTrialSent['description']);

		$this->assertEquals([NULL, FALSE], [$eTrialSent['deadline'], $eTrialSent['reminder']]);
		$this->assertTrue(str_contains($message, mb_lcfirst($eTrial['plant']['name'])) and str_contains($message, (string)$eTrial['season']), 'le message nomme l\'espèce et la saison, lu : '.$message);

		$this->send(['description' => ''] + $input);
		$this->assertEquals(NULL, TrialLib::getById($eTrial['id'])['description'], 'le message effacé');

		$data = $this->open('/trial/trial:update', $this->eUserStaff, ['id' => (string)$eTrial['id']]);
		$input = $this->getInput(new TrialUi()->update($data->e, $data->properties, $data->cFunder)->body, 'doUpdate');

		$this->assertEquals('', trim(strip_tags($input['description'])), '« Modifier l\'essai » ne le récrit pas');

	}

	/** Une variété ajoutée, le curseur revient dans la ligne d'ajout sans rouvrir la liste, qui la couvrirait. */
	public function testAddKeepsTheListClosed(): void {

		$eTrial = $this->createTrial();
		$data = new \stdClass();

		$this->replayPage('trial/variety:doCreate', NULL, 'POST', $this->eUserStaff, ['trial' => (string)$eTrial['id'], 'name' => 'Noire de Crimée'], data: $data);

		$template = new \AjaxTemplate();
		$view = $this->getView('trial/variety', 'doCreate');
		new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);

		$instructions = json_encode($template->formatInstructions());

		$shown = $this->evalNode('
			const placed = [];
			const input = {focus: () => placed.push("open")};
			const AutocompleteField = {focus: node => placed.push(node === input ? "closed" : "elsewhere")};
			const selectors = [];
			const qs = selector => { selectors.push(selector); return input; };

			const read = value => {

				if(Array.isArray(value) === false) {
					return;
				}

				if(value[0] === "eval") {
					eval(value[1][0]);
				} else if(value[0] === "focus") {
					input.focus();
				} else {
					value.forEach(read);
				}

			};

			read('.$instructions.');

			process.stdout.write(JSON.stringify({placed, selectors}));
		');

		if($shown === NULL) {
			return;
		}

		$this->assertEquals(['closed'], $shown['placed'], 'le curseur se pose une fois, la liste fermée');

		$html = new VarietyUi()->getList(TrialLib::getById($eTrial['id']), VarietyLib::getByTrial($eTrial));
		$this->assertEquals('name', $this->getDocument($html)->querySelector($shown['selectors'][0] ?? 'none')?->getAttribute('name'), 'dans le champ de la ligne d\'ajout');

	}

	private function send(array $input): void {

		$action = $this->replayPage('trial/trial:doUpdateInvitation', NULL, 'POST', $this->eUserStaff, $input);

		$this->setUser($this->eUserStaff);
		$this->assertTrue($action instanceof \RedirectAction, 'l\'invitation s\'envoie, lu : '.$this->describeThrown($action));

	}

	/** Ce que le navigateur envoie du formulaire tel qu'il s'affiche : ses champs, et le contenu de ses éditeurs. */
	private function getInput(string $html, string $action): array {

		$form = $this->getDocument($html)->querySelector('form[data-ajax-form="/trial/trial:'.$action.'"]');

		$fields = [];

		foreach($form->querySelectorAll('input[name]') as $field) {

			if(in_array($field->getAttribute('type'), ['checkbox', 'radio'], TRUE) === FALSE or $field->hasAttribute('checked')) {
				$fields[] = urlencode($field->getAttribute('name')).'='.urlencode((string)$field->getAttribute('value'));
			}

		}

		foreach($form->querySelectorAll('[data-editor]') as $editor) {
			$fields[] = urlencode($editor->getAttribute('data-name')).'='.urlencode($editor->innerHTML);
		}

		parse_str(implode('&', $fields), $input);

		return $input;

	}

}
?>
