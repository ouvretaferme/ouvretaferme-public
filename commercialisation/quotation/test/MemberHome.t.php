<?php
namespace quotation;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * L'accueil d'un réseau tel qu'une ferme membre le reçoit (décidé le 2026-12-24) : ce qui l'attend, les fermes qu'elle
 * partage ou le geste pour en partager une, et un menu sans les rubriques où elle n'aurait rien à lire. L'équipe garde son
 * accueil et toutes ses rubriques, puisque c'est là qu'elle ouvre une collecte ou un essai.
 *
 * Chaque accueil se lit par sa route et se prépare jusqu'au menu, sous le compte qui l'ouvre. Une rubrique que le menu ne
 * propose plus garde sa page.
 *
 * Décor : `CommunityDecorTest`, une transaction par méthode, avec les fonctionnalités des relevés et des essais allumées.
 * Le membre du réseau y gère deux fermes qui transmettent leurs prix et une qui ne les transmet pas. Les autres situations
 * viennent du décor de `FixtureLib` : `decor.f4.admin` administre F4, que ce réseau n'a pas, et `decor.f1.planning` est
 * membre de F1 sans l'administrer.
 *
 * Lancement : dev/test package=quotation file=MemberHome
 */
class MemberHomeTest extends CommunityDecorTest {

	use \structure\PageReplayFixture;

	const EMAIL_NOT_SHARED = 'decor.f4.admin@example.org';
	const EMAIL_NOT_ADMIN = 'decor.f1.planning@example.org';
	const EMAIL_WITHOUT_FARM = 'zztest.accueil.sans.ferme@example.org';

	public function setUp(): void {

		parent::setUp();

		if($this->seedFailure !== NULL) {
			return;
		}

		\structure\FeatureLib::updateFeature($this->eStructureNetwork, 'hasCommunityTrial', TRUE);

		// Sans le Lib, dispense des .t.php : le réseau du décor sert à d'autres tests, et ces cas partent d'un réseau qui n'a
		// ni collecte ni essai. La transaction rend tout.
		Collect::model()->whereCommunity($this->eStructureNetwork)->delete();
		\trial\Trial::model()->whereCommunity($this->eStructureNetwork)->delete();

		$this->forgetMemoization();

	}

	/** Sans collecte ni ferme qui transmet, sans essai lancé, ni l'une ni l'autre rubrique ; la page, elle, s'ouvre encore. */
	public function testTheMenuLeavesOutWhatIsEmpty(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$this->stopTransmitting();

		$this->assertEquals([FALSE, FALSE], $this->getMenu($this->eUserMember), 'rien à lire, rien au menu');
		$this->assertEquals([TRUE, TRUE], $this->getMenu($this->eUserAdmin), 'l\'équipe garde les deux');

		foreach(['releves-de-prix', 'essais'] as $path) {
			$action = $this->replayPage('/groupe/'.$this->eStructureNetwork['id'].'/'.$path, NULL, 'GET', $this->eUserMember, [], rethrow: TRUE);
			$this->assertTrue($action instanceof \CommunityAction, $path.' : la page s\'ouvre toujours : '.$this->describeThrown($action));
		}

	}

	/** Une collecte ouverte ou demandée ramène la rubrique, celle que l'équipe a laissée finir sans la demander non. */
	public function testACollectBringsItsEntryBack(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$this->stopTransmitting();

		$eCollect = $this->seedCollect(date('Y-m-d', \Clock::shift('-3 days')), FALSE, 'zzTest jamais demandée');
		$this->assertFalse($this->getMenu($this->eUserMember)[0], 'une collecte finie que personne n\'a demandée ne se montre pas');

		// Sans build(), dispense des .t.php : la date de la demande est l'état du cas
		Collect::model()->update($eCollect, ['requestedAt' => \Clock::datetime()]);
		$this->assertTrue($this->getMenu($this->eUserMember)[0], 'demandée, elle ramène la rubrique, même finie');

		CollectLib::delete($eCollect);
		$this->assertFalse($this->getMenu($this->eUserMember)[0], 'le témoin : sans elle, la rubrique repart');

		$this->seedCollect(date('Y-m-d', \Clock::shift('+10 days')), FALSE, 'zzTest ouverte');
		$this->assertTrue($this->getMenu($this->eUserMember)[0], 'ouverte, elle la ramène aussi');

	}

	/** Une collecte jamais demandée, à laquelle sa ferme a répondu, se retrouve après sa fin, par qui a répondu et lui seul. */
	public function testAnAnsweredCollectKeepsItsEntry(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$eUserOther = $this->seedUser(self::EMAIL_WITHOUT_FARM, 'Sans ferme');
		$this->seedMember($eUserOther, $this->eStructureNetwork, 'member');

		$eCollect = $this->seedCollect(date('Y-m-d', \Clock::shift('+3 days')), FALSE, 'zzTest répondue');
		$this->answer($this->producers[self::NAME_PRODUCER_FIRST]);

		$this->setClock(date('Y-m-d', \Clock::shift('+5 days')).' 10:00:00');

		$eCollect = CollectLib::getByIdForCommunity($this->eStructureNetwork, $eCollect['id']);
		$this->assertFalse($eCollect->isOpen(), 'le cas : la collecte est finie');

		// La nuit garde les fermes de la fin de la collecte, puis la ferme arrête de transmettre
		CollectLib::arrest($eCollect);
		$this->stopTransmitting();

		$this->assertTrue($this->getMenu($this->eUserMember)[0], 'qui a répondu la retrouve');
		$this->assertFalse($this->getMenu($eUserOther)[0], 'qui n\'a pas répondu ne la voit pas');

	}

	/** Une ferme qui transmet ses prix garde la rubrique sans aucune collecte : c'est là qu'elle arrête de les transmettre. */
	public function testAFarmThatTransmitsKeepsTheEntry(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$this->assertEquals([TRUE, FALSE], $this->getMenu($this->eUserMember), 'ses fermes transmettent : les relevés restent, les essais non');

		$this->stopTransmitting();
		$this->assertEquals([FALSE, FALSE], $this->getMenu($this->eUserMember), 'elles arrêtent : la rubrique part');

	}

	/** Un essai en préparation reste à l'équipe, lancé ou terminé il se montre au réseau. */
	public function testATrialBringsItsEntryOnceStarted(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$eTrial = $this->createTrial('zzTest essai');

		foreach([\trial\Trial::DRAFT => FALSE, \trial\Trial::OPEN => TRUE, \trial\Trial::CLOSED => TRUE] as $status => $expected) {
			$this->setStatus($eTrial, $status);
			$this->assertEquals($expected, $this->getMenu($this->eUserMember)[1], 'essai '.$status);
		}

	}

	/** La file porte la collecte tant qu'une ferme n'a pas répondu, et mène à la collecte ou à leur liste. */
	public function testTheQueueCarriesTheCollectsToFill(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$eCollect = $this->seedCollect(date('Y-m-d', \Clock::shift('+10 days')), TRUE, 'zzTest à remplir');
		$this->seedCollect(date('Y-m-d', \Clock::shift('-3 days')), TRUE, 'zzTest finie');

		$member = $this->open($this->eUserMember)->member;

		$this->assertEquals([$eCollect['id']], array_values($member['cCollect']->getIds()), 'la collecte ouverte attend ses fermes, la finie non');
		$this->assertTrue($this->hasLink($member, CollectUi::url($this->eStructureNetwork, $eCollect)), 'une seule collecte s\'ouvre directement');

		$eCollectSecond = $this->seedCollect(date('Y-m-d', \Clock::shift('+20 days')), TRUE, 'zzTest à remplir aussi');
		$member = $this->open($this->eUserMember)->member;

		$this->assertEquals(2, $member['cCollect']->count(), 'une seconde collecte l\'attend aussi');
		$this->assertTrue($this->hasLink($member, CommunityUi::url($this->eStructureNetwork)), 'à plusieurs, le lien mène à leur liste');

		CollectLib::delete($eCollectSecond);

		$this->answer($this->producers[self::NAME_PRODUCER_FIRST]);
		$this->assertEquals([$eCollect['id']], array_values($this->open($this->eUserMember)->member['cCollect']->getIds()), 'une ferme sur deux a répondu');

		$this->answer($this->producers[self::NAME_PRODUCER_SECOND]);
		$member = $this->open($this->eUserMember)->member;

		$this->assertTrue($member['cCollect']->empty(), 'les deux ont répondu : plus rien à faire');
		$this->assertFalse($this->hasLink($member, CollectUi::url($this->eStructureNetwork, $eCollect)), 'et le lien n\'est plus à l\'écran');

	}

	/** La file porte l'essai auquel le compte participe et qu'il n'a pas terminé, pas ceux des autres. */
	public function testTheQueueCarriesTheTrialsToFill(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$eTrial = $this->createTrial('zzTest essai suivi');
		$eTrialOther = $this->createTrial('zzTest essai des autres');

		\trial\ParticipantLib::createCollection($eTrial, [$this->eUserMember['id']]);
		\trial\ParticipantLib::createCollection($eTrialOther, [$this->eUserAdmin['id']]);

		$this->assertTrue($this->open($this->eUserMember)->member['cParticipant']->empty(), 'pas encore lancé, l\'essai n\'attend personne');

		$this->setStatus($eTrial, \trial\Trial::OPEN);
		$this->setStatus($eTrialOther, \trial\Trial::OPEN);

		$member = $this->open($this->eUserMember)->member;

		$this->assertEquals([$eTrial['id']], array_values($member['cParticipant']->getColumnCollection('trial')->getIds()), 'lancé, le sien l\'attend, pas l\'autre');
		$this->assertTrue($this->hasLink($member, \trial\ParticipantUi::urlEntry($eTrial)), 'et le lien ouvre sa saisie');

		\trial\ParticipantLib::start($member['cParticipant']->first());
		\trial\ParticipantLib::finish($member['cParticipant']->first());

		$this->assertTrue($this->open($this->eUserMember)->member['cParticipant']->empty(), 'terminé, il ne l\'attend plus');

	}

	/** La tuile « Ma ferme » : les fermes partagées, sinon le partage ou la création, selon ce que le compte peut faire. */
	public function testTheFarmTileFollowsWhatTheAccountCanDo(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$linkShare = \structure\StructureUi::urlCommunityFarmsMine($this->eStructureNetwork);
		$linkCreate = '/demarrer/ferme?network='.$this->eStructureNetwork['id'];

		$member = $this->open($this->eUserMember)->member;

		$shared = array_map(fn(\structure\Structure $eStructure) => $eStructure['id'], array_values($this->producers));
		$sharedRead = array_values($member['cStructureShared']->getIds());
		sort($shared);
		sort($sharedRead);

		$this->assertEquals($shared, $sharedRead, 'les trois fermes que le membre partage');
		$this->assertFalse($this->hasLink($member, $linkCreate), 'et rien ne lui propose d\'en créer une');

		foreach($member['cStructureShared'] as $eStructureShared) {
			$this->assertTrue($this->hasLink($member, \structure\SystemUi::urlUpdateShare($eStructureShared['eSystem'])), $eStructureShared['name'].' se décrit depuis l\'accueil');
		}

		foreach([
			self::EMAIL_NOT_SHARED => [\structure\StructureCommunityLib::SHARE, TRUE, FALSE, FALSE],
			self::EMAIL_NOT_ADMIN => [\structure\StructureCommunityLib::FARM, FALSE, TRUE, TRUE],
			self::EMAIL_WITHOUT_FARM => [\structure\StructureCommunityLib::FARM, FALSE, TRUE, FALSE]
		] as $email => [$state, $share, $create, $hasProducer]) {

			$eUser = ($email === self::EMAIL_WITHOUT_FARM) ? $this->seedUser($email, 'Sans ferme') : $this->getUser($email);

			if($this->assertDecorPresent($eUser->notEmpty(), 'le compte '.$email) === FALSE) {
				return;
			}

			$this->seedMember($eUser, $this->eStructureNetwork, 'member');

			$member = $this->open($eUser)->member;

			$this->assertEquals([[], $state, $hasProducer], [$member['cStructureShared']->getIds(), $member['state'], $member['hasProducer']], $email.' : sa situation');
			$this->assertEquals([$share, $create], [$this->hasLink($member, $linkShare), $this->hasLink($member, $linkCreate)], $email.' : partager sa ferme, ou en créer une');

		}

	}

	/** L'équipe garde son accueil, et un groupe d'un autre type le sien. */
	public function testTheTeamKeepsItsHome(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$data = $this->open($this->eUserMember);

		$this->assertTrue($data->member !== NULL, 'le témoin : un membre reçoit l\'accueil d\'une ferme');
		$this->assertFalse($data->onboardingApply, 'où la tuile « Ma ferme » remplace la mise en route');

		$data = $this->open($this->eUserAdmin);

		$this->assertTrue($data->member === NULL and $data->onboardingApply, 'l\'administrateur garde le sien, mise en route comprise');

		foreach(['advisor', 'supervisor'] as $role) {
			$this->seedMember($this->eUserMember, $this->eStructureNetwork, $role);
			$this->assertTrue($this->open($this->eUserMember)->member === NULL, $role.' aussi');
		}

	}

	/** Les deux rubriques qui peuvent manquer au menu de ce compte : les relevés, puis les essais. */
	private function getMenu(\user\User $eUser): array {

		$data = $this->open($eUser);

		$this->connect($eUser);
		$items = new \structure\StructureNetworkUi()->getNavItems($data->eStructure, FALSE, tabsEmpty: $data->tabsEmpty);
		$this->connect($this->eUserInitial);

		$this->assertTrue(array_key_exists('home', $items), 'le témoin : le menu porte l\'accueil');

		return [array_key_exists('quotation', $items), array_key_exists('trial', $items)];

	}

	/** L'accueil du réseau sous ce compte, préparé jusqu'au menu. */
	private function open(\user\User $eUser): \stdClass {

		$this->forgetMemoization();

		$data = new \stdClass();
		$action = $this->replayPage('/groupe/'.$this->eStructureNetwork['id'], NULL, 'GET', $eUser, [], data: $data, rethrow: TRUE);

		if($this->assertTrue($action instanceof \CommunityAction, 'l\'accueil s\'ouvre : '.$this->describeThrown($action)) === FALSE) {
			throw new \Exception('accueil fermé à '.$eUser['email']);
		}

		$view = new class(NULL, fn() => NULL) extends \View {

			public function getContentType(): string {
				return 'text/html';
			}

			public function render(\stdClass $data, ?\Template $template = NULL): void {}

		};

		$this->connect($eUser);
		$action->render($view);
		$this->connect($this->eUserInitial);

		return $data;

	}

	/** L'écran lie-t-il cette adresse ? Avec son guillemet fermant : une adresse plus longue la contient. */
	private function hasLink(array $member, string $url): bool {

		$html = new \learning\NetworkHomeUi()->getMember($this->eStructureNetwork, \dashboard\DashboardLib::getToday(), '', $member, '');

		return str_contains(html_entity_decode($html, ENT_QUOTES), 'href="'.$url.'"');

	}

	private function stopTransmitting(): void {

		foreach($this->producers as $eStructureProducer) {
			\structure\AffiliationLib::setContribution($eStructureProducer, $this->eStructureNetwork, FALSE);
		}

		$this->forgetMemoization();

	}

	private function createTrial(string $name): \trial\Trial {

		$ePlant = \reference\Plant::model()
			->select(['id', 'name'])
			->whereStatus(\reference\Plant::ACTIVE)
			->sort(['id' => SORT_ASC])
			->getCollection(0, 1)
			->first() ?? new \reference\Plant();

		if($this->assertDecorPresent($ePlant->notEmpty(), 'une espèce au référentiel') === FALSE) {
			throw new \Exception('référentiel vide');
		}

		// Sans build(), dispense des .t.php : le formulaire d'un essai n'est pas ce que ce fichier éprouve
		$eTrial = new \trial\Trial([
			'community' => $this->eStructureNetwork,
			'plant' => $ePlant,
			'name' => $name,
			'season' => \Clock::year(),
			'status' => \trial\Trial::DRAFT,
			'varieties' => 0,
			'criteria' => 0,
		]);

		$this->connect($this->eUserAdmin);
		\trial\TrialLib::create($eTrial);
		$this->connect($this->eUserInitial);

		return \trial\TrialLib::getById($eTrial['id']);

	}

	private function setStatus(\trial\Trial $eTrial, string $status): void {

		// Sans le Lib, dispense des .t.php : le lancer demande des variétés et des critères, que l'accueil ne lit pas
		\trial\Trial::model()->update($eTrial, ['status' => $status]);

	}

	private function connect(\user\User $eUser): void {
		\user\ConnectionLib::setOnline($eUser);
		$this->forgetMemoization();
	}

	private function getUser(string $email): \user\User {
		return \user\User::model()->select(\user\User::getSelection())->whereEmail($email)->get();
	}

}
?>
