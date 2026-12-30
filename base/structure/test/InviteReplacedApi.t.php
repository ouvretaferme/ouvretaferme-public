<?php
namespace structure;

/**
 * Une invitation envoyée à une adresse ne sert qu'une fois : une autre limite était ramenée à 1 derrière un 201. Elle est
 * maintenant refusée sous le nom de son champ, et l'invitation sans adresse garde la limite envoyée.
 *
 * Lancement : dev/test package=structure file=InviteReplacedApi
 */
class InviteReplacedApiTest extends \dev\ApiTest {

	protected function getTransactionModel(): \ModuleModel {
		return new InviteModel();
	}

	private function getRole(): Role {

		$eRole = RoleLib::getByStructure($this->eStructure, withAdmin: FALSE)->first();

		if($eRole === NULL) {
			throw new \Exception('La structure de référence n\'a aucun rôle attribuable par l\'API');
		}

		return $eRole;

	}

	/** Une adresse en .invalid, et l'API n'envoie pas d'e-mail : rien ne part. */
	private function getBody(array $more = []): array {

		return $more + [
			'memberRole' => $this->getRole()['id'],
			'email' => 'api-remplace-'.uniqid().'@example.invalid',
			'limit' => NULL,
			'expiresAt' => NULL
		];

	}

	private function count(): int {
		return Invite::model()->whereStructure($this->eStructure)->count();
	}

	public function testLimitWithEmailIsRefused(): void {

		$before = $this->count();

		foreach([5, '5', 2.0, 0, '0', -1] as $limit) {

			$response = $this->callApi('POST', 'invite', body: $this->getBody(['limit' => $limit]));

			$this->assertEquals([400, ['Invite::limit.unavailable']], [$response['status'], array_column($response['body'], 'code')], json_encode($limit));
			$this->assertDiffer(\api\AlertUi::getError('Api::property.unavailable', ['property' => 'limit']), $response['body'][0]['message'] ?? NULL, 'la phrase est celle du champ');

		}

		$this->assertEquals($before, $this->count(), 'aucune invitation ne se crée');

	}

	/** Ce que le message conseille, la limite qui s'écrit et l'absence de limite passent. */
	public function testSingleUseIsAccepted(): void {

		foreach([NULL, '', 1, '1', 1.0] as $limit) {

			$response = $this->callApi('POST', 'invite', body: $this->getBody(['limit' => $limit]));

			$this->assertEquals([201, 1], [$response['status'], $response['body']['limit'] ?? NULL], json_encode($limit));

		}

	}

	public function testLimitWithoutEmailIsKept(): void {

		foreach([NULL, ''] as $email) {
			foreach([5, 0, 1, NULL] as $limit) {

				$response = $this->callApi('POST', 'invite', body: $this->getBody(['email' => $email, 'limit' => $limit]));

				$this->assertEquals(201, $response['status'], json_encode($response['body']));
				$this->assertEquals($limit, $response['body']['limit'], json_encode([$email, $limit]));

			}
		}

	}

	public function testWrongTypeIsRefused(): void {

		foreach([NULL, 'api-remplace-'.uniqid().'@example.invalid'] as $email) {
			foreach([FALSE, TRUE, 'x', ['x'], 1.5] as $limit) {

				$response = $this->callApi('POST', 'invite', body: $this->getBody(['email' => $email, 'limit' => $limit]));

				$this->assertEquals([400, ['Invite::limit.check']], [$response['status'], array_column($response['body'], 'code')], json_encode([$email, $limit]));

			}
		}

	}

	/** Une adresse ou un rôle refusés portent l'erreur : la limite ne dépend plus de rien et n'est pas accusée. */
	public function testInvalidEmailOrRoleStaysAlone(): void {

		foreach([
			'Invite::email.check' => ['email' => 'pas une adresse'],
			'Invite::memberRole.check' => ['memberRole' => 999999999],
		] as $code => $more) {

			$response = $this->callApi('POST', 'invite', body: $this->getBody($more + ['limit' => 5]));

			$this->assertEquals([400, [$code]], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));

		}

	}

	/** Une invitation lue se recrée telle quelle, une fois la première révoquée. */
	public function testReadInviteIsRecreated(): void {

		foreach([$this->getBody(), $this->getBody(['email' => NULL, 'limit' => 5])] as $body) {

			$create = $this->callApi('POST', 'invite', body: $body);
			$this->assertEquals(201, $create['status'], json_encode($create['body']));

			$read = $this->callApi('GET', 'invite/{id}', get: ['id' => $create['body']['id']])['body'];
			$this->assertEquals(200, $this->callApi('DELETE', 'invite/{id}', get: ['id' => $read['id']])['status']);

			$again = $this->callApi('POST', 'invite', body: array_intersect_key($read, $body));

			$this->assertEquals(201, $again['status'], json_encode($again['body']));
			$this->assertEquals(array_intersect_key($read, $body), array_intersect_key($again['body'], $body));

		}

	}

	public function testDocumentedExampleIsAccepted(): void {

		$libModule = new \dev\ModuleLib();
		$libModule->load();

		$properties = \dev\ApiDocLib::buildOpenApiSpec([Invite::class], $libModule)['components']['schemas']['InviteWrite']['properties'];

		// La référence du rôle vient de la structure, les autres valeurs sont celles de l'exemple
		$response = $this->callApi('POST', 'invite', body: ['memberRole' => $this->getRole()['id']] + array_map(fn(array $property) => $property['example'], $properties));

		$this->assertEquals(201, $response['status'], json_encode($response['body']));

	}

	/** L'écran n'est pas jugé : la limite postée avec une adresse est ramenée à 1 sans erreur, comme avant. */
	public function testScreenIsNotJudged(): void {

		$eInvite = new Invite([
			'structure' => $this->eStructure,
			'type' => Invite::MEMBER,
			'cRole' => RoleLib::getByStructure($this->eStructure, withAdmin: FALSE)
		]);

		$fw = new \FailWatch();

		$eInvite->build(['memberRole', 'email', 'limit'], $this->getBody(['limit' => '5']), new \PropertyList('create'));

		$this->assertTrue($fw->ok(), json_encode($fw->format()));
		$this->assertEquals(1, $eInvite['limit']);

	}

}
?>
