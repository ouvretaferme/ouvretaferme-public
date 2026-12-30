<?php
namespace api;

/**
 * Un renouvellement ne tourne qu'une fois, même quand deux demandes arrivent ensemble, et celle qui perd ne coupe pas
 * la connexion, sauf si elle arrive entre l'écriture du jeton d'accès successeur et celle de son renouvellement : elle
 * ne voit alors aucun successeur dans le délai de grâce et se prend pour un rejeu. Ce créneau n'est pas joué ici.
 *
 * league contrôle le renouvellement (`isRefreshTokenRevoked()`) au début de l'échange, puis révoque le jeton d'accès et
 * le renouvellement, et émet la paire suivante. Le contrôle prend le renouvellement : la seconde demande le trouve pris
 * alors que le jeton d'accès vit encore. Le cas se joue ici sans concurrence : le contrôle de la première demande est
 * appelé avant l'échange de la seconde, dans l'ordre où le serveur les entrelacerait. La suite de l'échange de la
 * première ne relit pas le renouvellement : elle obtient sa paire, qui reste valide tant que la lignée reste ouverte.
 *
 * Lancement : dev/test package=api file=RefreshTokenRace
 */
class RefreshTokenRaceTest extends OAuthTest {

	public function testCheckedBeforeTheSecondExchangeYieldsOnePair(): void {

		$eClient = $this->createClient(isOfficial: TRUE);

		$connection = $this->connect($eClient, $this->eUser)['body'];

		$eAccessToken = $this->getAccessTokenByJwt($connection['access_token']);

		$eRefreshToken = RefreshToken::model()
			->select(['tokenId'])
			->whereAccessToken($eAccessToken)
			->get();

		// La première demande passe le contrôle de league avant que la seconde ne commence
		$firstPasses = (new RefreshTokenRepositoryLib()->isRefreshTokenRevoked($eRefreshToken['tokenId']) === FALSE);

		$second = $this->refresh($eClient, $connection['refresh_token']);

		$this->assertTrue($firstPasses, 'la première demande passe le contrôle');
		$this->assertEquals(
			[400, 'invalid_grant'],
			[$second['status'], $second['body']['error'] ?? NULL],
			'la seconde demande du même renouvellement est refusée (statut '.$second['status'].')'
		);
		$this->assertFalse($this->getAccessTokenByJwt($connection['access_token'])['revoked'], 'le perdant ne coupe pas la connexion : la paire de la première demande reste valide');
		$this->assertEquals(1, AccessToken::model()->whereClient($eClient)->count(), 'aucun jeton émis pour le perdant');

	}

	public function testReplayAfterRotationCutsTheConnection(): void {

		$eClient = $this->createClient(isOfficial: TRUE);

		$this->setClock('2026-12-17 09:00:00');

		$connection = $this->connect($eClient, $this->eUser)['body'];
		$renewed = $this->refresh($eClient, $connection['refresh_token'])['body'];

		$this->setClock('2026-12-17 10:00:00');

		$replay = $this->refresh($eClient, $connection['refresh_token']);

		$this->assertEquals([400, 'invalid_grant'], [$replay['status'], $replay['body']['error'] ?? NULL], 'le renouvellement rejoué est refusé');
		$this->assertTrue($this->getAccessTokenByJwt($renewed['access_token'])['revoked'], 'et la connexion tombe');

	}

	public function testReplayWithinTheGraceGivesTheSamePair(): void {

		$eClient = $this->createClient(isOfficial: TRUE);

		$this->setClock('2026-12-17 09:00:00');

		$connection = $this->connect($eClient, $this->eUser)['body'];
		$renewed = $this->refresh($eClient, $connection['refresh_token'])['body'];

		$this->setClock('2026-12-17 09:00:20');

		$replay = $this->refresh($eClient, $connection['refresh_token']);

		$this->assertEquals(200, $replay['status'], 'le rejeu dans le délai est accepté');
		$this->assertTrue($this->getAccessTokenByJwt($replay['body']['access_token'])->is($this->getAccessTokenByJwt($renewed['access_token'])), 'il rend le jeton d\'accès de la rotation');
		$this->assertFalse($this->getAccessTokenByJwt($renewed['access_token'])['revoked'], 'la connexion reste ouverte');

	}

	/**
	 * @return array{status: int, body: array, headers: array}
	 */
	private function refresh(Client $eClient, string $refreshToken): array {

		return $this->callToken([
			'grant_type' => 'refresh_token',
			'client_id' => $eClient['clientId'],
			'refresh_token' => $refreshToken,
		]);

	}

}
?>
