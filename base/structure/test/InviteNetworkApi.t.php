<?php
namespace structure;

/**
 * Une invitation créée par l'API dans un réseau, où le conseiller s'invite par e-mail seulement
 * (`Invite::requiresEmail()`), ce que la description de `email` annonce (`DevObserverUi::apiFields()`).
 * Les autres cas de la ressource sont dans `InviteApi`, joué sur une ferme.
 *
 * Lancement : dev/test package=structure file=InviteNetworkApi
 */
class InviteNetworkApiTest extends \dev\ApiTest {

	const STRUCTURE = FixtureLib::G3;

	/** Compte du décor commun sans structure, qui administre le réseau le temps du test : une clé ne vaut qu'au nom d'un administrateur, et ce réseau n'en a pas */
	const EMAIL_KEY = 'decor.sans.structure@example.org';

	protected function getTransactionModel(): \ModuleModel {
		return new InviteModel();
	}

	/** Le conseiller sans adresse est refusé sans rien écrire, et la même invitation passe avec son adresse. */
	public function testAdvisorNeedsAnEmail(): void {

		$response = $this->createInvite('advisor', NULL);

		$this->assertEquals(400, $response['status'], 'un lien pour un conseiller est refusé');
		$this->assertEquals('Invite::email.admin', $response['body'][0]['code'] ?? NULL, 'le refus nomme l\'adresse');
		$this->assertEquals(0, $this->countLinks('advisor'), 'aucun lien n\'est créé');

		$response = $this->createInvite('advisor', 'api-test-'.uniqid().'@example.invalid');

		$this->assertEquals(201, $response['status'], 'le même envoi passe avec une adresse');

	}

	/** L'encadrant et le producteur d'un réseau gardent leur lien. */
	public function testOthersKeepTheirLink(): void {

		foreach(['supervisor', 'member'] as $fqn) {

			$response = $this->createInvite($fqn, NULL);

			$this->assertEquals(201, $response['status'], $fqn.' s\'invite par un lien');
			$this->assertEquals(1, $this->countLinks($fqn), $fqn.' : le lien est créé');

		}

	}

	private function createInvite(string $fqn, ?string $email): array {

		return $this->callApi('POST', 'invite', body: [
			'memberRole' => RoleLib::getOne($this->eStructure, $fqn)['id'],
			'email' => $email,
			'limit' => NULL,
			'expiresAt' => NULL
		]);

	}

	/** Les liens en attente pour ce rôle : le décor n'en porte aucun, ce que `setUp()` vérifie. */
	private function countLinks(string $fqn): int {

		return new InviteModel()
			->whereStructure($this->eStructure)
			->whereMemberRole(RoleLib::getOne($this->eStructure, $fqn))
			->whereEmail(NULL)
			->count();

	}

	public function setUp(): void {

		parent::setUp();

		// Hors build(), comme le pose `InviteLib::acceptMember()` : le décor adhère sans invitation
		MemberLib::create(new Member([
			'user' => \user\UserLib::getByEmail(self::EMAIL_KEY),
			'structure' => $this->eStructure,
			'role' => RoleLib::getOne($this->eStructure, 'admin'),
			'status' => Member::IN
		]));

		foreach(['advisor', 'supervisor', 'member'] as $fqn) {

			if($this->countLinks($fqn) !== 0) {
				throw new \Exception('Le réseau du décor porte déjà un lien d\'invitation pour le rôle '.$fqn);
			}

		}

	}

}
?>
