<?php
namespace network;

require_once __DIR__.'/../../structure/test/PageReplayFixture.php';

/**
 * Le décor des tests d'une ferme dans un réseau (ProducerSheet, ProducerList, PersonSheet) : le réseau G3, sa ferme F2, rattachée sans
 * partager sa production, et sa ferme F1, qui la partage (`\structure\FixtureLib`). Un compte neuf y prend le rôle qu'un
 * cas demande, dans la transaction de `TransactionTest`, et une page se lit par son adresse sous le compte choisi.
 */
abstract class ProducerDecorTest extends \dev\TransactionTest {

	use \structure\PageReplayFixture;

	const ADVISOR = 'decor.g3.conseiller@example.org';

	/** Membre producteur de G3, administrateur de F1, sans lien avec F2. */
	const FARMER = 'decor.f1.admin@example.org';

	protected \structure\Structure $eStructureNetwork;

	protected function getTransactionModel(): \ModuleModel {
		return Producer::model();
	}

	public function init(): void {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$this->eStructureNetwork = \structure\StructureLib::getById(\structure\FixtureLib::G3);

	}

	protected function getUser(string $email): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail($email)
			->get();

	}

	/** Un compte neuf, qui a ce rôle dans chacun de ces réseaux. */
	protected function createMember(string $fqn, \Collection $cStructure): \user\User {

		$eUser = new \user\User([
			'firstName' => 'zzTest',
			'lastName' => 'Membre',
			'email' => 'zztest.network.sheet.'.uniqid().'@example.org',
			'visibility' => \user\User::PUBLIC,
			'roleCustomer' => FALSE,
			'roleProducer' => FALSE,
			'roleConsultant' => TRUE,
			'roleTeacher' => FALSE
		]);

		// Hors build() : le domaine réservé et uniqid() assurent ce que build() vérifierait de l'adresse.
		\user\UserLib::create($eUser);

		foreach($cStructure as $eStructure) {

			// Hors build(), comme le pose `InviteLib::acceptMember()`.
			\structure\MemberLib::create(new \structure\Member([
				'user' => $eUser,
				'structure' => $eStructure,
				'role' => \structure\RoleLib::getOne($eStructure, $fqn),
				'status' => \structure\Member::IN
			]));

		}

		return \user\UserLib::getById($eUser['id']);

	}

	/** Un sous-groupe neuf, où ces comptes sont rangés. */
	protected function createSection(\structure\Structure $eStructure, string $name, array $users): \structure\Section {

		$eSection = new \structure\Section([
			'structure' => $eStructure,
			'name' => $name
		]);

		// Hors build() : le nom est neuf dans ce groupe, seule chose que build() vérifierait.
		\structure\SectionLib::create($eSection);

		foreach($users as $eUser) {
			\structure\SectionLib::associateUser($eSection, $eUser);
		}

		return $eSection;

	}

	/** Une invitation par adresse, neuve, qui attend sa réponse. */
	protected function createInvite(\structure\Structure $eStructure, \user\User $eUserAdmin, string $role, \structure\Section $eSection = new \structure\Section()): \structure\Invite {

		$eInvite = new \structure\Invite([
			'type' => \structure\Invite::MEMBER,
			'structure' => $eStructure,
			'memberRole' => \structure\RoleLib::getOne($eStructure, $role),
			'memberSection' => $eSection,
			'email' => 'zztest.network.invite.'.uniqid().'@example.org',
			'sendMail' => FALSE
		]);

		// Hors build() : l'adresse est neuve et le rôle vient du groupe. build() refuserait un étudiant sans promotion, l'état ancien que le test veut.
		$this->under($eUserAdmin, fn() => \structure\InviteLib::create($eInvite));

		return $eInvite;

	}

	/** La fiche de la ferme dans G3, neuve faute de reprise sur cette base. */
	protected function getProducer(int $structure): Producer {

		$read = fn() => Producer::model()
			->select(['id'])
			->whereCommunity($this->eStructureNetwork)
			->whereStructureProducer($structure)
			->get();

		$eProducer = $read();

		if($eProducer->empty()) {

			ProducerLib::synchronizeAffiliation(\structure\Affiliation::model()
				->select(['user', 'structureProducer', 'structureCommunity' => ['type', 'communityType']])
				->whereStructureProducer($structure)
				->whereStructureCommunity($this->eStructureNetwork)
				->get());

			$eProducer = $read();

		}

		return ProducerLib::getByIdForCommunity($this->eStructureNetwork, $eProducer['id']);

	}

	/** Une page lue sous `$eUser`, par son adresse ou par sa route (`package/fichier:page`) : ce qu'elle lève, et ce qu'elle a préparé. */
	protected function openPage(string $path, array $input, \user\User $eUser): array {

		$data = new \stdClass();
		$action = $this->replayPage($path, NULL, 'GET', $eUser, $input, data: $data, rethrow: TRUE);

		return [$action, $data];

	}

	/** Les données d'un onglet de G3 telles que la vue les reçoit. */
	protected function openCommunity(string $tab, \user\User $eUser): \stdClass {
		return $this->renderPage('groupe/'.\structure\FixtureLib::G3.'/'.$tab, ['id' => (string)\structure\FixtureLib::G3], $eUser);
	}

	/** Les données d'une page de groupe telles que la vue les reçoit : le gabarit en prépare une part, dont la carte et le filtre par sous-groupe. */
	protected function renderPage(string $path, array $input, \user\User $eUser): \stdClass {

		[$action] = $this->openPage($path, $input, $eUser);

		$view = new class(NULL, fn() => NULL) extends \View {

			public \stdClass $data;

			public function getContentType(): string {
				return 'text/html';
			}

			public function render(\stdClass $data, ?\Template $template = NULL): void {
				$this->data = $data;
			}

		};

		// Le gabarit lit encore le sous-groupe dans l'adresse, que le rejeu a rendue avec l'état du processus
		[$getInitial, $_GET] = [$_GET, $input];

		try {
			$this->under($eUser, fn() => $action->render($view));
		} finally {
			$_GET = $getInitial;
		}

		return $view->data;

	}

	protected function setPlace(int $structure, ?string $place): void {

		// Hors Lib : `SystemLib::update()` irait chercher l'altitude et le territoire de ce point.
		\structure\System::model()
			->whereStructure($structure)
			->update(['place' => $place, 'placeLngLat' => ($place === NULL) ? NULL : [3.1, 45.6]]);

	}

	protected function under(\user\User $eUser, \Closure $play): mixed {

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($eUser);

		try {
			return $play();
		} finally {
			\user\ConnectionLib::setOnline($eUserInitial);
		}

	}

}
?>
