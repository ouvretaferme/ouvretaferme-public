<?php
namespace structure;

/**
 * Ce que l'équipe d'un réseau lit de la production d'une ferme qui entre : rien tant que la ferme ne l'a pas décidé,
 * même quand le réseau le demande (décidé le 2026-12-23). Les deux portes d'entrée, l'invitation et le partage d'une
 * ferme par un membre, se jouent avec le formulaire que l'écran rend, posté tel quel ou l'accès allumé. Une ferme déjà
 * membre garde ce qu'elle a choisi, que le réseau éteigne sa demande ou la rallume. Avant de partager, la ferme lit qui
 * verra quoi, et la phrase suit ce que les droits ouvrent vraiment, profil par profil.
 *
 * Décor : le réseau G3, qui demande la production des fermes, avec F1 qui l'accorde et F2 qui ne l'accorde pas, et deux
 * fermes du lecteur principal, F6 et F7, qui n'y sont pas ; F7 partage la sienne avec G4, le témoin. La formation G2,
 * avec son enseignant et son élève.
 * Isolation : une transaction par méthode, annulée en tearDown() (`CommunityRouteTest`).
 *
 * Lancement : dev/test package=structure file=AffiliationJoin
 */
class AffiliationJoinTest extends CommunityRouteTest {

	public function testInviteLeavesProductionClosed(): void {

		if($this->assertFixtures() === FALSE or $this->assertAsked() === FALSE) {
			return;
		}

		$this->assertEquals([\RedirectAction::class], $this->join([]), 'le formulaire de l\'invitation, posté tel quel, fait entrer la ferme');
		$this->assertEquals([0], $this->getShares(self::STRUCTURE_SHARED, FixtureLib::G3), 'sans l\'accès à sa production');
		$this->assertFalse($this->isReadByAdvisor(self::STRUCTURE_SHARED), 'que le conseiller du réseau ne lit pas');

		// La ferme allume l'accès après coup, sur « Mes fermes ».
		$action = $this->postAs('structure/community:doUpdateStructureRight', $this->user, [
			'id' => (string)FixtureLib::G3,
			'structureProducer' => (string)self::STRUCTURE_SHARED,
			'right' => 'shareProduction',
			'audience' => (string)Community::STAFF,
			'value' => '1'
		]);

		$this->assertEquals(\ReloadAction::class, $action[0], 'la ferme allume l\'accès, lu : '.json_encode($action));
		$this->assertEquals([Community::STAFF], $this->getShares(self::STRUCTURE_SHARED, FixtureLib::G3), 'l\'équipe l\'a');
		$this->assertTrue($this->isReadByAdvisor(self::STRUCTURE_SHARED), 'et le conseiller lit sa production');

	}

	public function testInviteGrantsWhatIsSwitchedOn(): void {

		if($this->assertFixtures() === FALSE or $this->assertAsked() === FALSE) {
			return;
		}

		// Le public des membres, que le réseau ne demande pas, est posté à la main avec celui de l'équipe.
		$this->assertEquals([\RedirectAction::class], $this->join(['shareProduction' => ['', (string)Community::STAFF, (string)Community::MEMBER]]), 'l\'accès allumé sur l\'invitation');
		$this->assertEquals([Community::STAFF], $this->getShares(self::STRUCTURE_SHARED, FixtureLib::G3), 'est accordé à l\'équipe, et à elle seule');
		$this->assertTrue($this->isReadByAdvisor(self::STRUCTURE_SHARED), 'qui lit la production de la ferme');

	}

	/**
	 * Le membre qui partage une seconde ferme : la même question, sur l'autre formulaire.
	 */
	public function testShareStructure(): void {

		if($this->assertFixtures() === FALSE or $this->assertAsked() === FALSE) {
			return;
		}

		$this->assertEquals([\RedirectAction::class], $this->join([]), 'le lecteur entre dans le réseau avec une première ferme');

		$sharesWitness = $this->getShares(self::STRUCTURE_SHARING_ONLY, FixtureLib::G4);
		$this->assertTrue($sharesWitness !== [] and in_array(0, $sharesWitness, TRUE) === FALSE, 'le témoin : la seconde partage sa production avec G4');

		$input = $this->getShareInput(self::STRUCTURE_SHARING_ONLY);

		$this->assertEquals(\ReloadAction::class, $this->postAs('structure/community:doShareStructure', $this->user, $input)[0], 'le formulaire du partage, posté tel quel, fait entrer la seconde ferme');
		$this->assertEquals([0], $this->getShares(self::STRUCTURE_SHARING_ONLY, FixtureLib::G3), 'sans l\'accès à sa production');
		$this->assertEquals($sharesWitness, $this->getShares(self::STRUCTURE_SHARING_ONLY, FixtureLib::G4), 'et sans toucher à ce qu\'elle donne à un autre groupe');

		AffiliationLib::removeStructure($this->getStructure(self::STRUCTURE_SHARING_ONLY), $this->getStructure(FixtureLib::G3));
		$this->forgetMemoized();

		$this->assertEquals([], $this->getShares(self::STRUCTURE_SHARING_ONLY, FixtureLib::G3), 'la ferme repart');

		$this->assertEquals(\ReloadAction::class, $this->postAs('structure/community:doShareStructure', $this->user, ['shareProduction' => ['', (string)Community::STAFF]] + $input)[0], 'puis revient, l\'accès allumé');
		$this->assertEquals([Community::STAFF], $this->getShares(self::STRUCTURE_SHARING_ONLY, FixtureLib::G3), 'et l\'équipe l\'a');

		AffiliationLib::removeStructure($this->getStructure(self::STRUCTURE_SHARING_ONLY), $this->getStructure(FixtureLib::G3));
		$this->forgetMemoized();

		$this->assertEquals(\ReloadAction::class, $this->postAs('structure/community:doShareStructure', $this->user, $input)[0], 'une ferme qui partageait repart et revient');
		$this->assertEquals([0], $this->getShares(self::STRUCTURE_SHARING_ONLY, FixtureLib::G3), 'son accord d\'avant ne revient pas avec elle');

	}

	/**
	 * La demande du réseau ne touche à aucune ferme déjà membre.
	 */
	public function testAskLeavesMembersAlone(): void {

		if($this->assertFixtures() === FALSE or $this->assertAsked() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure(FixtureLib::G3);

		// Hors build(), dispense des .t.php : G3 n'a pas d'administrateur dans le décor, et le rôle est lu sur G3.
		MemberLib::create(new Member([
			'user' => new \user\User(['id' => $this->user]),
			'structure' => $eStructure,
			'role' => RoleLib::getOne($eStructure, 'admin'),
			'status' => Member::IN
		]));

		$this->forgetMemoized();

		// `structures` est le nombre de fermes prévenues que l'écran fait confirmer : F2 seule ne partage pas.
		$input = ['id' => (string)FixtureLib::G3, 'right' => 'shareProduction', 'audience' => (string)Community::STAFF, 'structures' => '1'];

		foreach(['0' => [], '1' => [Community::STAFF]] as $value => $asked) {

			$action = $this->postAs('structure/community:doUpdateShare', $this->user, $input + ['value' => (string)$value]);
			$this->forgetMemoized();

			$this->assertEquals($asked, $this->getStructure(FixtureLib::G3)->askedCommunityAudiences('shareProduction'), 'la demande passe à '.$value.', lu : '.json_encode($action));
			$this->assertEquals([Community::STAFF], array_values(array_unique($this->getShares(FixtureLib::F1, FixtureLib::G3))), 'demande à '.$value.' : F1 partage encore');
			$this->assertEquals([0], array_values(array_unique($this->getShares(FixtureLib::F2, FixtureLib::G3))), 'demande à '.$value.' : F2 ne partage toujours pas');

		}

	}

	/**
	 * La phrase promet les ateliers aux membres quand un autre membre du réseau lit le profil de la ferme, et seulement là.
	 */
	public function testShareSaysWhoReadsTheProfile(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		foreach([Structure::NONE => FALSE, Structure::MEMBERS => TRUE, Structure::PUBLIC => TRUE] as $visibility => $isRead) {

			$this->setProfileVisibility($visibility);
			\user\ConnectionLib::setOnline(\user\UserLib::getById($this->userOther, \user\User::getSelection()));

			$this->assertEquals($isRead, $this->getStructure(self::STRUCTURE_SHARING_ONLY)->canReadProfile(), 'profil '.$visibility.' : un autre membre du réseau le lit ou non');

			$text = $this->getShareText($this->communitySharing, $this->user);

			$this->assertEquals($isRead, preg_match('/^Les membres du réseau verront [^.]*ateliers/', $text) === 1, 'profil '.$visibility.' : la phrase le dit, lue : '.$text);
			$this->assertEquals($isRead === FALSE, str_contains($text, 'le nom et le lieu de votre ferme sur la carte'), 'profil '.$visibility.' : fermé, elle dit ce que la carte montre encore');
			$this->assertEquals($isRead === FALSE, preg_match('/L\'équipe du réseau verra aussi [^.]*ateliers[^.]* statistiques, sans son nom/', $text) === 1, 'profil '.$visibility.' : et ce que son équipe en lit, statistiques comprises');

		}

	}

	/**
	 * Dans une formation, le profil fermé de la ferme n'y change rien : apportée par un étudiant, elle n'atteint que les
	 * formateurs, apportée par un formateur, elle atteint aussi les étudiants.
	 */
	public function testShareSaysWhoReadsInATraining(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->setProfileVisibility(Structure::NONE);

		$eStructure = $this->getStructure(FixtureLib::G2);

		foreach(['decor.g2.enseignant@example.org' => Community::STAFF, 'decor.g2.eleve@example.org' => Community::MEMBER] as $email => $audience) {

			$eUser = \user\User::model()
				->select('id')
				->whereEmail($email)
				->get();

			if($this->assertDecorPresent($eUser->notEmpty(), $email) === FALSE) {
				return;
			}

			$text = $this->getShareText(FixtureLib::G2, $eUser['id']);

			$this->assertTrue(preg_match('/^Les formateurs [^.]*verront le nom, le lieu et les données de production/', $text) === 1, $email.' : les formateurs lisent sa ferme, lu : '.$text);
			$this->assertEquals($eStructure->reachesCommunityAudience('shareProduction', Community::MEMBER, [$audience]), str_contains($text, 'étudiants'), $email.' : les étudiants, selon qui apporte la ferme, lu : '.$text);

		}

	}

	/**
	 * Sans demande du réseau, aucun de ces cas ne prouverait rien.
	 */
	private function assertAsked(): bool {

		$eStructure = $this->getStructure(FixtureLib::G3);

		return $this->assertDecorPresent($eStructure->isNetwork() and $eStructure->askedCommunityAudiences('shareProduction') === [Community::STAFF], 'le réseau G3 demande la production des fermes pour son équipe');

	}

	/**
	 * L'invitation par lien au réseau, ouverte par le lecteur principal, dont le formulaire part avec sa première ferme et
	 * `$input` par-dessus. Rend la classe de l'action levée, suivie des échecs d'un refus.
	 */
	private function join(array $input): array {

		$eStructure = $this->getStructure(FixtureLib::G3);

		// Hors build(), dispense des .t.php : le lien que la page des membres crée, sans adresse à vérifier.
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

		InviteLib::create($eInvite);

		\user\ConnectionLib::setOnline(\user\UserLib::getById($this->user, \user\User::getSelection()));

		$eInvite = InviteLib::getByKey($eInvite['key']);

		InviteLib::prepareShare($eInvite);
		InviteLib::prepareTos($eInvite, \user\ConnectionLib::getOnline());

		$inputForm = $this->getFormInput(new InviteUi()->checkMember($eInvite), '/structure/invite:doJoin');

		\user\ConnectionLib::setOnline(new \user\User());
		$this->forgetMemoized();

		$action = $this->postAs('structure/invite:doJoin', $this->user, $input + ['structureProducer' => (string)self::STRUCTURE_SHARED, 'charter' => '1', 'tos' => '1'] + $inputForm);

		return ($action[0] === \FailAction::class) ? $action : [$action[0]];

	}

	/**
	 * Le formulaire du partage, préparé comme `shareStructure` le prépare.
	 */
	private function getShareInput(int $structure): array {
		return $this->getFormInput($this->getShareHtml(FixtureLib::G3, $structure, $this->user), '/structure/community:doShareStructure');
	}

	private function setProfileVisibility(string $visibility): void {

		// Hors build(), dispense des .t.php : le réglage ne se propose que là où le profil se lit.
		Structure::model()
			->whereId(self::STRUCTURE_SHARING_ONLY)
			->update(['profileVisibility' => $visibility]);

		$this->forgetMemoized();

	}

	/**
	 * Ce que la ferme F7 lit avant tout champ : le panneau d'un réseau l'écrit en tête de son formulaire, l'assistant d'une
	 * formation à son étape « Votre système ».
	 */
	private function getShareText(int $structureCommunity, int $user): string {

		$document = new \DOMDocument();
		@$document->loadHTML('<?xml encoding="utf-8"?>'.$this->getShareHtml($structureCommunity, self::STRUCTURE_SHARING_ONLY, $user));

		$nodes = new \DOMXPath($document)->query('//section[@data-step="1"]//p | //form[@data-ajax-form="/structure/community:doShareStructure"]/p');

		$this->assertTrue($nodes->length > 0, 'l\'écran annonce ce que le groupe verra');

		return $nodes->item(0)?->textContent ?? '';

	}

	/**
	 * L'écran du partage de la ferme `$structure` avec le groupe, tel que `$user` le reçoit.
	 */
	private function getShareHtml(int $structureCommunity, int $structure, int $user): string {

		$this->forgetMemoized();
		\user\ConnectionLib::setOnline(\user\UserLib::getById($user, \user\User::getSelection()));

		$eStructure = $this->getStructure($structureCommunity);
		$eStructureProducer = $this->getStructure($structure);

		$eSystem = SystemLib::getByStructure($eStructureProducer);
		$eSystem['structure'] = $eStructureProducer;
		$eSystem['cProduction'] = ProductionLib::getByStructure($eStructureProducer);

		$class = StructureUi::getClass($eStructure);
		$html = new $class()->shareStructure($eStructure, CommunityLib::getByStructure($eStructure), MemberLib::countByStructure($eStructure), $eStructureProducer, $eSystem)->body;

		\user\ConnectionLib::setOnline(new \user\User());
		$this->forgetMemoized();

		return $html;

	}

	/**
	 * Ce que le navigateur envoie du formulaire `$action` : ses champs nommés, une case ou un bouton radio seulement cochés.
	 */
	private function getFormInput(string $html, string $action): array {

		$document = new \DOMDocument();
		@$document->loadHTML('<?xml encoding="utf-8"?>'.$html);

		$fields = [];
		$xpath = new \DOMXPath($document);

		foreach($xpath->query('//form[@data-ajax-form="'.$action.'"]//input[@name]') as $input) {

			if(in_array($input->getAttribute('type'), ['checkbox', 'radio'], TRUE) and $input->hasAttribute('checked') === FALSE) {
				continue;
			}

			$fields[] = urlencode($input->getAttribute('name')).'='.urlencode($input->getAttribute('value'));

		}

		parse_str(implode('&', $fields), $values);

		$this->assertTrue(array_key_exists('shareProduction', $values), 'le formulaire '.$action.' pose la question de la production');

		return $values;

	}

	/**
	 * L'accès donné par la ferme au groupe, relu en base sur chacun de ses rattachements.
	 */
	private function getShares(int $structureProducer, int $structureCommunity): array {

		return Affiliation::model()
			->select(['shareProduction'])
			->whereStructureProducer($structureProducer)
			->whereStructureCommunity($structureCommunity)
			->getCollection()
			->makeArray(fn(Affiliation $eAffiliation) => $eAffiliation['shareProduction']->get());

	}

	private function isReadByAdvisor(int $structure): bool {

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.g3.conseiller@example.org')
			->get();

		$this->assertTrue($eUser->notEmpty(), 'le conseiller du réseau');

		$this->forgetMemoized();
		\user\ConnectionLib::setOnline($eUser);

		$isRead = $this->getStructure($structure)->canObserveProduction();

		\user\ConnectionLib::setOnline(new \user\User());
		$this->forgetMemoized();

		return $isRead;

	}

}
?>
