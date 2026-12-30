<?php
namespace api;

require_once __DIR__.'/../vendor/autoload.php';

use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\RefreshTokenTrait;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;

class RefreshTokenRepositoryLib implements RefreshTokenRepositoryInterface {

	/**
	 * Le délai, en secondes après la rotation, pendant lequel le rejeu d'un renouvellement rend la paire qui lui a
	 * succédé : le temps qu'une application qui a perdu la réponse, sur un réseau qui coupe, renvoie sa demande.
	 */
	const REPLAY_GRACE = 30;

	private static AccessToken $eAccessTokenReplayed;

	private static RefreshToken $eRefreshTokenGrace;

	/**
	 * Le renouvellement que la rotation a émis, quand `isRefreshTokenRevoked()` vient d'accepter un rejeu dans le délai
	 * de grâce, et vide sinon : `RefreshTokenGrantLib` le rend au lieu d'émettre une paire neuve.
	 */
	public static function getGrace(): RefreshToken {
		return self::$eRefreshTokenGrace ?? new RefreshToken();
	}

	/**
	 * Coupe la lignée du renouvellement rejoué que `isRefreshTokenRevoked()` vient de refuser, s'il y en a un, et
	 * oublie ce rejeu : la statique survit à l'échange dans un processus qui en sert plusieurs.
	 */
	public static function revokeReplayed(): void {

		$eAccessToken = self::$eAccessTokenReplayed ?? new AccessToken();
		self::$eAccessTokenReplayed = new AccessToken();

		if($eAccessToken->notEmpty()) {
			AccessTokenLib::revokeLineage($eAccessToken);
		}

	}

	public function getNewRefreshToken(): ?RefreshTokenEntityInterface {

		return new class implements RefreshTokenEntityInterface {
			use EntityTrait, RefreshTokenTrait;
		};

	}

	public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void {

		$eAccessToken = AccessToken::model()
			->select(AccessToken::getSelection())
			->whereTokenId($refreshTokenEntity->getAccessToken()->getIdentifier())
			->get();

		$eRefreshToken = new RefreshToken([
			'tokenId' => $refreshTokenEntity->getIdentifier(),
			'accessToken' => $eAccessToken,
			'expiryDateTime' => $refreshTokenEntity->getExpiryDateTime()->format('Y-m-d H:i:s'),
		]);

		RefreshToken::model()->insert($eRefreshToken);

	}

	public function revokeRefreshToken(string $tokenId): void {

		RefreshToken::model()->whereTokenId($tokenId)->update(['revoked' => TRUE]);

	}

	public function isRefreshTokenRevoked(string $tokenId): bool {

		self::$eRefreshTokenGrace = new RefreshToken();

		$eRefreshToken = RefreshToken::model()
			->select([
				'revoked',
				'accessToken' => [
					'reference', 'name', 'revoked', 'revokedAt', 'origin',
					'client' => ['isOfficial', 'isConfidential']
				]
			])
			->whereTokenId($tokenId)
			->get();

		if($eRefreshToken->empty()) {
			return TRUE;
		}

		// Un renouvellement déjà tourné qui revient a été copié : l'application légitime ou celui qui l'a pris
		// détient le jeton qui lui a succédé, et rien ne dit lequel des deux le rejoue. Pour un client public, la
		// lignée entière tombe (RFC 9700, 4.14.2). La coupure se fait à la réponse de la route
		// (`/api/oauth/token`), cette méthode n'étant qu'une question posée par league au milieu de l'échange.
		// Sauf dans le délai de grâce : la paire qui lui a succédé n'a pas encore tourné, et l'application qui a perdu la
		// réponse de sa rotation la reçoit à nouveau.
		// Un jeton d'accès encore vivant dit que la rotation n'est pas allée au bout : le renouvellement vient d'être pris
		// par le contrôle d'un échange en cours, que league n'a pas encore mené jusqu'à révoquer le jeton d'accès, ou qu'il
		// a refusé ensuite. Aucun successeur n'existe, personne n'en détient un, et la lignée reste ouverte.
		if(
			$eRefreshToken['revoked'] and
			$eRefreshToken['accessToken']['revoked'] and
			$eRefreshToken['accessToken']['client']['isConfidential'] === FALSE
		) {

			$eRefreshTokenSuccessor = self::getSuccessorInGrace($eRefreshToken['accessToken']);

			if($eRefreshTokenSuccessor->notEmpty()) {
				self::$eRefreshTokenGrace = $eRefreshTokenSuccessor;
				return FALSE;
			}

			self::$eAccessTokenReplayed = $eRefreshToken['accessToken'];

		}

		// Le jeton d'accès révoqué par le départ d'un membre ou la perte de son rôle emporte le
		// renouvellement : sans ce renvoi, une application garderait l'accès un mois de plus.
		if(
			$eRefreshToken['revoked'] or
			$eRefreshToken['accessToken']['revoked']
		) {
			return TRUE;
		}

		// Le contrôle prend le renouvellement : league ne le révoque qu'après l'avoir contrôlé (`revokeRefreshToken()`),
		// et deux renouvellements simultanés le liraient tous deux libre. L'UPDATE conditionnel n'aboutit qu'une fois.
		// Celui qui le perd est refusé sans être pris pour un rejeu : le gagnant détient le successeur, et couper la
		// lignée ferait perdre son accès à l'application qui a envoyé deux fois le même renouvellement. Un perdant qui
		// n'arrive qu'entre l'écriture du jeton d'accès successeur et celle de son renouvellement ne voit encore aucun
		// successeur dans le délai de grâce : il est pris pour un rejeu, et la lignée du gagnant tombe.
		$affected = RefreshToken::model()
			->whereTokenId($tokenId)
			->whereRevoked(FALSE)
			->update(['revoked' => TRUE]);

		if($affected === 0) {
			return TRUE;
		}

		// Relais vers AccessTokenRepositoryLib::persistNewAccessToken(), appelé juste après par league
		// pour le même échange : league ne transmet jamais le jeton d'origine à cette méthode. Le jeton neuf entre
		// dans la lignée de celui qu'il remplace. Le jeton de l'application officielle n'a pas de référence à
		// transmettre.
		AccessTokenRepositoryLib::setPendingParent($eRefreshToken['accessToken']);

		if($eRefreshToken['accessToken']->isOfficial() === FALSE) {
			AccessTokenRepositoryLib::setPendingReference($eRefreshToken['accessToken']['reference']);
		}

		AccessTokenRepositoryLib::setPendingName($eRefreshToken['accessToken']['name']);

		return FALSE;

	}

	/**
	 * Le renouvellement émis par la rotation de ce jeton, s'il a moins de `REPLAY_GRACE` secondes et qu'il n'a pas
	 * encore tourné. La rotation révoque le jeton d'accès remplacé : la date de cette révocation ouvre le délai, et un jeton
	 * d'accès successeur encore vivant dit que son renouvellement n'a pas tourné à son tour, ni été coupé.
	 */
	private static function getSuccessorInGrace(AccessToken $eAccessToken): RefreshToken {

		if(
			$eAccessToken['revokedAt'] === NULL or
			$eAccessToken['revokedAt'] < date('Y-m-d H:i:s', \Clock::shift('-'.self::REPLAY_GRACE.' seconds'))
		) {
			return new RefreshToken();
		}

		$mAccessTokenSuccessor = AccessToken::model()
			->select(['id'])
			->whereParent($eAccessToken)
			->whereRevoked(FALSE);

		return RefreshToken::model()
			->select([
				'tokenId', 'expiryDateTime',
				'accessToken' => ['tokenId', 'expiryDateTime', 'scopes']
			])
			->whereAccessToken('IN', $mAccessTokenSuccessor->getSql())
			->get();

	}

}
?>
