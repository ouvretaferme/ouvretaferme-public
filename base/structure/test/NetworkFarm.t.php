<?php
namespace structure;

require_once __DIR__.'/PageReplayFixture.php';

/**
 * Décrire une ferme partagée avec un réseau, et en créer une depuis lui (décidé le 2026-12-24).
 *
 * « Mes fermes » propose à la personne de partager les seules fermes qu'elle administre, puis de décrire celles qu'elle
 * partage. Le panneau de la description se ferme sur la page qui l'a ouvert, quand le même envoi, dans l'assistant d'une
 * formation, passe à l'étape suivante. Une ferme créée depuis un réseau ramène à « Mes fermes », tant que la personne en
 * est membre et que le réseau est ouvert.
 *
 * Chaque geste passe par sa page, avec le formulaire que l'écran rend.
 *
 * Décor : le réseau G4 et la ferme F4, que son administrateur n'a rattachée à aucun groupe. Ce compte planifie aussi chez
 * F5, sans l'administrer. F1 est la ferme d'un autre compte, la formation G2 le groupe qui n'est pas un réseau.
 * Isolation : une transaction par méthode, annulée en tearDown() (`CommunityRouteTest`).
 *
 * Lancement : dev/test package=structure file=NetworkFarm
 */
class NetworkFarmTest extends CommunityRouteTest {

	use PageReplayFixture;

	/** Administre F4 et planifie chez F5. */
	const FARMER = 'decor.f4.admin@example.org';

	/** Un atelier coché : F4 n'en a aucun, et le formulaire en demande un. */
	const PRODUCTIONS = [
		'fqn' => ['maraichage' => 'maraichage'],
		'organic' => ['maraichage' => Production::NO]
	];

	public function tearDown(): void {
		parent::tearDown();
		ProductionLib::deleteCache($this->getStructure(FixtureLib::F4));
		\user\ConnectionLib::setOnline(new \user\User());
	}

	/** Le panneau d'un réseau écrit, puis rend la main à la page d'où il s'est ouvert. */
	public function testThePanelSavesThenGivesTheScreenBack(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$input = $this->getPanelInput(FixtureLib::F4);

		if($input === NULL) {
			return;
		}

		$action = $this->replayPage('structure/system:doUpdateShare', NULL, 'POST', $this->getUser(self::FARMER), ['totalArea' => '3.5', 'ph' => '6.2'] + self::PRODUCTIONS + $input);

		$this->assertTrue($action instanceof \ReloadAction, 'l\'envoi ferme le panneau et relit la page : '.$this->describeThrown($action));
		$this->assertEquals(['totalArea' => 3.5, 'ph' => 6.2], $this->getSystem(FixtureLib::F4)->extracts(['totalArea', 'ph']), 'et la description est écrite');

	}

	/** Le même envoi depuis l'assistant d'une formation, qui passe à son étape suivante. */
	public function testTheAssistantMovesToItsNextStep(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eUser = $this->getUser(self::FARMER);
		$eStructure = $this->getStructure(FixtureLib::G2);
		$this->joinAs($eUser, $eStructure, 'student');

		\user\ConnectionLib::setOnline($eUser);

		$eStructureProducer = $this->getStructure(FixtureLib::F4);

		$eSystem = SystemLib::getByStructure($eStructureProducer);
		$eSystem['structure'] = $eStructureProducer;
		$eSystem['cProduction'] = ProductionLib::getByStructure($eStructureProducer);

		$html = new StructureEducationUi()->shareStructure($eStructure, CommunityLib::getByStructure($eStructure), MemberLib::countByStructure($eStructure), $eStructureProducer, $eSystem)->body;
		$input = $this->getFormInput($html, '/structure/system:doUpdateShare');

		$this->assertFalse(array_key_exists('origin', $input), 'l\'assistant ne se dit pas venu d\'un réseau');

		$action = $this->replayPage('structure/system:doUpdateShare', NULL, 'POST', $eUser, ['totalArea' => '4.5'] + self::PRODUCTIONS + $input);

		$this->assertTrue($action instanceof \ViewAction, 'l\'envoi rend sa réponse à l\'assistant : '.$this->describeThrown($action));
		$this->assertEquals(4.5, $this->getSystem(FixtureLib::F4)['totalArea'], 'et la description est écrite');

	}

	/** La ferme d'un autre compte, et celle où la personne travaille sans l'administrer : ni l'écran ni l'envoi. */
	public function testOnlyWhoManagesTheFarmDescribesIt(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eUser = $this->getUser(self::FARMER);
		$input = $this->getPanelInput(FixtureLib::F4);

		if($input === NULL) {
			return;
		}

		foreach([
			FixtureLib::F1 => 'la ferme d\'un autre compte',
			FixtureLib::F5 => 'la ferme où il planifie sans l\'administrer'
		] as $structure => $case) {

			$eSystem = $this->getSystem($structure);

			if($this->assertDecorPresent($eSystem->notEmpty(), 'le système de la ferme '.$structure) === FALSE) {
				return;
			}

			$screen = $this->replayPage('structure/system:updateShare', NULL, 'GET', $eUser, ['id' => (string)$eSystem['id']]);
			$this->assertRefused($screen, $case.' : l\'écran');

			$post = $this->replayPage('structure/system:doUpdateShare', NULL, 'POST', $eUser, ['id' => (string)$eSystem['id'], 'totalArea' => '7.5'] + self::PRODUCTIONS + $input);
			$this->assertRefused($post, $case.' : l\'envoi');

			$this->assertEquals($eSystem['totalArea'], $this->getSystem($structure)['totalArea'], $case.' : rien n\'est écrit');

		}

	}

	/** Un réseau ne propose que ce que la personne peut faire de ses fermes, avant puis après le partage. */
	public function testMyFarmsOffersWhatThePersonCanDo(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eUser = $this->getUser(self::FARMER);
		$this->joinAs($eUser, $eStructure);

		$linkShare = fn(int $structure): string => StructureNetworkUi::urlShareStructure($eStructure, new Structure(['id' => $structure]));
		$linkDescribe = SystemUi::urlUpdateShare($this->getSystem(FixtureLib::F4));

		$html = $this->getMyFarms($eStructure, $eUser);

		$this->assertEquals([TRUE, FALSE], [$this->hasLink($html, $linkShare(FixtureLib::F4)), $this->hasLink($html, $linkDescribe)], 'F4 se partage, et ne se décrit pas encore');
		$this->assertFalse(str_contains($html, encode(FixtureLib::DECOR[FixtureLib::F5]['name'])), 'F5, qu\'il n\'administre pas, n\'est pas proposée');

		$action = $this->replayPage('structure/community:doShareStructure', NULL, 'POST', $eUser, ['id' => (string)$eStructure['id'], 'structureProducer' => (string)FixtureLib::F4, 'shareProduction' => ['']]);
		$this->assertTrue($action instanceof \ReloadAction, 'le partage : '.$this->describeThrown($action));

		$html = $this->getMyFarms($eStructure, $eUser);

		$this->assertEquals([FALSE, TRUE], [$this->hasLink($html, $linkShare(FixtureLib::F4)), $this->hasLink($html, $linkDescribe)], 'partagée, elle se décrit et ne se partage plus');

	}

	/** La carte d'une ferme partagée dit ce que le réseau en lit : son équipe seule, ou ses membres quand le profil leur est ouvert. */
	public function testMyFarmsSaysWhoReadsTheFarm(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eUser = $this->getUser(self::FARMER);
		$this->joinAs($eUser, $eStructure);

		$html = $this->getMyFarms($eStructure, $eUser);
		$this->assertFalse(str_contains($html, 'son système de culture'), 'le témoin : une ferme à partager n\'en dit rien');

		$action = $this->replayPage('structure/community:doShareStructure', NULL, 'POST', $eUser, ['id' => (string)$eStructure['id'], 'structureProducer' => (string)FixtureLib::F4, 'shareProduction' => ['']]);
		$this->assertTrue($action instanceof \ReloadAction, 'le partage : '.$this->describeThrown($action));

		foreach([Structure::NONE => 'L\'équipe du réseau voit ses ateliers', Structure::MEMBERS => 'Les membres du réseau voient ses ateliers', Structure::PUBLIC => 'Les membres du réseau voient ses ateliers'] as $visibility => $expected) {

			// Écriture directe d'une colonne du décor : la carte lit la ferme par ses rattachements, sans le cache de `StructureLib::update()`.
			Structure::model()
				->whereId(FixtureLib::F4)
				->update(['profileVisibility' => $visibility]);

			$this->assertTrue(str_contains($this->getMyFarms($eStructure, $eUser), $expected), 'profil '.$visibility.' : '.$expected);

		}

	}

	/** La ferme créée depuis un réseau y revient, s'il l'attend encore. */
	public function testAFarmCreatedFromTheNetworkComesBackToIt(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eUser = $this->getUser(self::FARMER);
		$start = StructureUi::urlStart($this->getStructure(FixtureLib::F4));

		$this->assertEquals($start, $this->finishCreation($eUser, []), 'sans réseau, la ferme va à « Par quoi commencer »');
		$this->assertEquals($start, $this->finishCreation($eUser, ['network' => (string)$eStructure['id']]), 'le réseau d\'un autre ne la reçoit pas');

		$this->joinAs($eUser, $eStructure);
		$this->assertEquals(StructureUi::urlCommunityFarmsMine($eStructure), $this->finishCreation($eUser, ['network' => (string)$eStructure['id']]), 'membre, elle revient sur ses fermes du réseau');

		$eInvite = new Invite([
			'structure' => $eStructure,
			'type' => Invite::MEMBER,
			'memberRole' => RoleLib::getOne($eStructure, 'member'),
			'email' => NULL,
			'limit' => NULL,
			'expiresAt' => NULL,
			'notifyEmail' => FALSE,
			'sendMail' => FALSE
		]);

		// Hors build(), dispense des .t.php : le lien que la page des membres crée, sans adresse à vérifier.
		InviteLib::create($eInvite);

		$this->assertEquals($eInvite->getLink().'&structureProducer='.FixtureLib::F4, $this->finishCreation($eUser, ['network' => (string)$eStructure['id'], 'inviteKey' => $eInvite['key']]), 'une invitation l\'emporte sur le réseau');

		$eStructureEducation = $this->getStructure(FixtureLib::G2);
		$this->joinAs($eUser, $eStructureEducation, 'student');
		$this->assertEquals($start, $this->finishCreation($eUser, ['network' => (string)$eStructureEducation['id']]), 'un groupe de formation n\'est pas un réseau');

		foreach([(string)FixtureLib::F4, '', '0', '-1', '2147483647', 'zz', '1 OR 1'] as $network) {
			$this->assertEquals($start, $this->finishCreation($eUser, ['network' => $network]), 'ni '.$network);
		}

		// Hors du Lib, qui préviendrait les membres : seul l'état du réseau compte ici
		Structure::model()
			->whereId($eStructure)
			->update(['status' => Structure::CLOSED]);

		$this->forgetMemoized();
		$this->assertEquals($start, $this->finishCreation($eUser, ['network' => (string)$eStructure['id']]), 'le réseau fermé entre-temps ne la reçoit plus');

	}

	/** L'identifiant du réseau traverse la création : le choix du profil, les informations, puis les ateliers. */
	public function testTheCreationCarriesTheNetwork(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$network = $this->communitySharing;
		$eUser = $this->getUser(self::FARMER);

		// Ce que `main\PageLib::common()` pose avant toute page
		$data = new \stdClass();
		$data->ccStructureUser = StructureLib::getByUser($eUser, withFeature: TRUE, index: ['type', 'id']);
		$data->nStructureUser = $data->ccStructureUser->countByDepth();

		$action = $this->replayPage('/demarrer/ferme', NULL, 'GET', $eUser, ['network' => (string)$network], server: ['HTTP_X_REQUESTED_WITH' => 'ajax'], data: $data);

		if($this->assertTrue($action instanceof \ViewAction, 'le choix du profil s\'ouvre : '.$this->describeThrown($action)) === FALSE) {
			return;
		}

		\user\ConnectionLib::setOnline($eUser);

		$html = new StructureProducerUi()->create($data->e)->body;
		$this->assertTrue($this->hasLink($html, '/demarrer/ferme?producerType='.Structure::REAL.'&network='.$network), 'chaque profil porte le réseau');

		$data->e['producerType'] = Structure::REAL;
		$input = $this->getFormInput(new StructureProducerUi()->create($data->e)->body, '/structure/structure:doCreate');
		$this->assertEquals((string)$network, $input['network'] ?? NULL, 'le formulaire des informations aussi');

		$eSystem = $this->getSystem(FixtureLib::F4);
		$this->assertEquals('/structure/system:updateProductions?id='.$eSystem['id'].'&network='.$network, SystemUi::urlUpdateProductions($eSystem, eStructureNetwork: new Structure(['id' => $network])), 'la création mène aux ateliers avec lui');

		$data = new \stdClass();
		$action = $this->replayPage('structure/system:updateProductions', NULL, 'GET', $eUser, ['id' => (string)$eSystem['id'], 'network' => (string)$network], data: $data);
		$this->assertTrue($action instanceof \ViewAction, 'les ateliers s\'ouvrent : '.$this->describeThrown($action));

		\user\ConnectionLib::setOnline($eUser);
		$input = $this->getFormInput(new SystemUi()->updateProductions($data->e), '/structure/system:doUpdateProductions');
		$this->assertEquals((string)$network, $input['network'] ?? NULL, 'et leur formulaire le renvoie');

	}

	/** Un refus de droit, et pas une panne ni une donnée manquante. */
	private function assertRefused(\Throwable $thrown, string $label): void {
		$this->assertTrue($thrown instanceof \NotAction and str_contains((string)$this->getRefusedText($thrown), 'access is not allowed'), $label.' : '.$this->describeThrown($thrown));
	}

	/** Ce que le navigateur envoie du panneau « Décrire ma ferme » de cette ferme, ouvert par son administrateur. */
	private function getPanelInput(int $structure): ?array {

		$eUser = $this->getUser(self::FARMER);

		$data = new \stdClass();
		$action = $this->replayPage('structure/system:updateShare', NULL, 'GET', $eUser, ['id' => (string)$this->getSystem($structure)['id']], data: $data);

		if($this->assertTrue($action instanceof \ViewAction, 'le panneau s\'ouvre à qui administre la ferme : '.$this->describeThrown($action)) === FALSE) {
			return NULL;
		}

		\user\ConnectionLib::setOnline($eUser);

		$input = $this->getFormInput(new SystemUi()->updateSharePanel($data->e)->body, '/structure/system:doUpdateShare');
		$this->assertEquals(SystemUi::ORIGIN_NETWORK, $input['origin'] ?? NULL, 'son formulaire se dit venu d\'un réseau');

		return $input;

	}

	/** Le choix des ateliers, dernière étape de la création d'une ferme : l'adresse où il mène. */
	private function finishCreation(\user\User $eUser, array $input): string {

		$action = $this->replayPage('structure/system:doUpdateProductions', NULL, 'POST', $eUser, $input + [
			'id' => (string)$this->getSystem(FixtureLib::F4)['id']
		] + self::PRODUCTIONS);

		$this->forgetMemoized();

		return ($action instanceof \RedirectAction) ?
			new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action) :
			$this->describeThrown($action);

	}

	/** « Mes fermes » de ce réseau, tel que ce compte le lit. */
	private function getMyFarms(Structure $eStructure, \user\User $eUser): string {

		$this->forgetMemoized();

		$data = new \stdClass();
		$action = $this->replayPage('/groupe/'.$eStructure['id'].'/mes-fermes', NULL, 'GET', $eUser, [], data: $data);

		if($this->assertTrue($action instanceof \CommunityAction, '« Mes fermes » s\'ouvre : '.$this->describeThrown($action)) === FALSE) {
			return '';
		}

		\user\ConnectionLib::setOnline($eUser);

		return new StructureNetworkUi()->getShareChoice($data->eStructure, $data->cStructure, $data->cStructureShared, $data->hasProducer);

	}

	/** Avec le guillemet fermant : une adresse plus longue la contient. */
	private function hasLink(string $html, string $url): bool {
		return str_contains(html_entity_decode($html, ENT_QUOTES), 'href="'.$url.'"');
	}

	/** Ce que le navigateur envoie du formulaire `$action` : ses champs, une case ou un bouton radio seulement cochés. */
	private function getFormInput(string $html, string $action): array {

		$document = new \DOMDocument();
		@$document->loadHTML('<?xml encoding="utf-8"?>'.$html);

		$xpath = new \DOMXPath($document);
		$form = '//form[@data-ajax-form="'.$action.'"]';

		$this->assertEquals(1, $xpath->query($form)->length, 'l\'écran porte le formulaire '.$action);

		$fields = [];

		foreach($xpath->query($form.'//input[@name] | '.$form.'//select[@name]//option[@selected]') as $node) {

			if(in_array($node->getAttribute('type'), ['checkbox', 'radio'], TRUE) and $node->hasAttribute('checked') === FALSE) {
				continue;
			}

			$name = ($node->nodeName === 'option') ? $xpath->query('ancestor::select', $node)->item(0)->getAttribute('name') : $node->getAttribute('name');
			$fields[] = urlencode($name).'='.urlencode($node->getAttribute('value'));

		}

		parse_str(implode('&', $fields), $values);

		return $values;

	}

	private function getSystem(int $structure): System {

		return System::model()
			->select(['id', 'structure', 'totalArea', 'ph'])
			->whereStructure($structure)
			->get();

	}

	private function getUser(string $email): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail($email)
			->get();

	}

	private function joinAs(\user\User $eUser, Structure $eStructure, string $role = 'member'): void {

		// Hors build(), dispense des .t.php : son étape `known` refuserait le rôle d'une autre structure, et celui-ci est lu sur elle
		MemberLib::create(new Member([
			'user' => $eUser,
			'structure' => $eStructure,
			'role' => RoleLib::getOne($eStructure, $role),
			'status' => Member::IN
		]));

		$this->forgetMemoized();

	}

}
?>
