<?php
namespace api;

/**
 * Un code d'autorisation ne s'échange qu'une fois, même quand deux demandes arrivent ensemble.
 *
 * league contrôle le code (`isAuthCodeRevoked()`) au début de l'échange, émet le jeton, puis révoque le code
 * (`revokeAuthCode()`) à la fin. Deux demandes qui se suivent de près lisent donc toutes deux le code libre si la
 * seconde le lit avant que la première ne le révoque. Le cas se joue ici sans concurrence : le contrôle de la
 * seconde demande est appelé avant l'échange de la première, dans l'ordre où le serveur les entrelacerait.
 *
 * Lancement : dev/test package=api file=AuthCodeRace
 */
class AuthCodeRaceTest extends OAuthTest {

	public function testCheckedBeforeTheFirstExchangeYieldsOneToken(): void {

		$eClient = $this->createClient(isOfficial: TRUE);

		$verifier = bin2hex(random_bytes(32));
		$code = $this->authorize($eClient, $this->eUser, $verifier);

		$eAuthCode = AuthCode::model()
			->select(['code'])
			->whereClient($eClient)
			->get();

		// La seconde demande passe le contrôle de league avant que la première n'ait révoqué le code, sous le client que
		// league vient de valider pour elle
		AuthCodeRepositoryLib::setPendingClient($eClient);
		$secondPasses = (new AuthCodeRepositoryLib()->isAuthCodeRevoked($eAuthCode['code']) === FALSE);

		$first = $this->callToken([
			'grant_type' => 'authorization_code',
			'client_id' => $eClient['clientId'],
			'redirect_uri' => self::REDIRECT_URI,
			'code' => $code,
			'code_verifier' => $verifier,
		]);

		$this->assertFalse(
			$secondPasses and $first['status'] === 200,
			'deux demandes du même code obtiennent chacune un jeton (seconde : '.($secondPasses ? 'passe' : 'refusée').', première : '.$first['status'].')'
		);

	}

	/**
	 * Un échange refusé après le contrôle, ici sur une adresse de retour fausse, consomme le code (RFC 6749, 4.1.2) :
	 * le bon échange qui suit est refusé.
	 */
	public function testRefusedAfterTheCheckConsumesTheCode(): void {

		$eClient = $this->createClient(isOfficial: TRUE);

		$verifier = bin2hex(random_bytes(32));
		$code = $this->authorize($eClient, $this->eUser, $verifier);

		$post = [
			'grant_type' => 'authorization_code',
			'client_id' => $eClient['clientId'],
			'redirect_uri' => self::REDIRECT_URI,
			'code' => $code,
			'code_verifier' => $verifier,
		];

		$this->assertEquals(400, $this->callToken(['redirect_uri' => 'https://example.org/autre'] + $post)['status'], 'l\'adresse de retour fausse est refusée');
		$this->assertEquals(1, $this->countRevokedCodes($eClient), 'et le code est pris');
		$this->assertEquals(400, $this->callToken($post)['status'], 'le bon échange qui suit est refusé');

	}

	/**
	 * Un échange refusé avant le contrôle, ici sur le secret faux d'un client confidentiel, ne consomme rien : le bon
	 * échange qui suit aboutit.
	 */
	public function testRefusedBeforeTheCheckKeepsTheCode(): void {

		$eClient = $this->createClient(isOfficial: TRUE);

		$verifier = bin2hex(random_bytes(32));
		$code = $this->authorize($eClient, $this->eUser, $verifier);

		// Hors build() : le client confidentiel n'a pas de formulaire, le test pose directement son secret haché
		Client::model()->update($eClient, [
			'isConfidential' => TRUE,
			'secret' => password_hash('bon-secret', PASSWORD_DEFAULT),
		]);

		$post = [
			'grant_type' => 'authorization_code',
			'client_id' => $eClient['clientId'],
			'redirect_uri' => self::REDIRECT_URI,
			'code' => $code,
			'code_verifier' => $verifier,
		];

		$this->assertEquals(401, $this->callToken(['client_secret' => 'faux-secret'] + $post)['status'], 'le secret faux est refusé');
		$this->assertEquals(0, $this->countRevokedCodes($eClient), 'sans prendre le code');
		$this->assertEquals(200, $this->callToken(['client_secret' => 'bon-secret'] + $post)['status'], 'le bon échange qui suit aboutit');

	}

	/**
	 * league contrôle le code avant de vérifier qu'il appartient au client qui le présente : le code d'une autre
	 * personne présenté sous un autre client public est refusé sans être pris, et son vrai client l'échange encore.
	 */
	public function testCodeOfAnotherClientIsNotConsumed(): void {

		$eClient = $this->createClient(isOfficial: TRUE);
		$eClientOther = $this->createClient(isOfficial: TRUE);

		$verifier = bin2hex(random_bytes(32));
		$code = $this->authorize($eClient, $this->eUser, $verifier);

		$post = [
			'grant_type' => 'authorization_code',
			'client_id' => $eClient['clientId'],
			'redirect_uri' => self::REDIRECT_URI,
			'code' => $code,
			'code_verifier' => $verifier,
		];

		$other = $this->callToken(['client_id' => $eClientOther['clientId']] + $post);

		$this->assertEquals(400, $other['status'], 'le code présenté sous un autre client est refusé');
		$this->assertEquals(0, $this->countRevokedCodes($eClient), 'sans être pris');
		$this->assertEquals(200, $this->callToken($post)['status'], 'son vrai client l\'échange encore');

	}

	private function countRevokedCodes(Client $eClient): int {

		return AuthCode::model()
			->whereClient($eClient)
			->whereRevoked(TRUE)
			->count();

	}

	/**
	 * Le rejeu qui suit l'échange reste refusé : la garde que le correctif déplace ne doit pas l'ouvrir.
	 */
	public function testReplayAfterTheExchangeIsRefused(): void {

		$eClient = $this->createClient(isOfficial: TRUE);

		$verifier = bin2hex(random_bytes(32));
		$code = $this->authorize($eClient, $this->eUser, $verifier);

		$post = [
			'grant_type' => 'authorization_code',
			'client_id' => $eClient['clientId'],
			'redirect_uri' => self::REDIRECT_URI,
			'code' => $code,
			'code_verifier' => $verifier,
		];

		$this->assertEquals(200, $this->callToken($post)['status'], 'le premier échange aboutit');

		$replay = $this->callToken($post);

		$this->assertEquals(400, $replay['status'], 'le rejeu est refusé');
		$this->assertEquals('invalid_grant', $replay['body']['error'] ?? NULL);
		$this->assertEquals(1, AccessToken::model()->whereClient($eClient)->count(), 'un seul jeton émis');

	}

}
?>
