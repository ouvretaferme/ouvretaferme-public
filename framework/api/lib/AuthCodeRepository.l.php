<?php
namespace api;

require_once __DIR__.'/../vendor/autoload.php';

use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Entities\Traits\AuthCodeTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;

class AuthCodeRepositoryLib implements AuthCodeRepositoryInterface {

	use \Notifiable;

	private static Client $eClientPending;

	/**
	 * Le client que league a résolu pour l'échange en cours (`ClientRepositoryLib::getClientEntity()`), vide s'il est
	 * inconnu. Un client confidentiel au secret faux est refusé avant le contrôle du code.
	 */
	public static function setPendingClient(Client $eClient): void {
		self::$eClientPending = $eClient;
	}

	public function getNewAuthCode(): AuthCodeEntityInterface {

		return new class implements AuthCodeEntityInterface {
			use EntityTrait, TokenEntityTrait, AuthCodeTrait;
		};

	}

	public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void {

		$eClient = ClientLib::getByClientId($authCodeEntity->getClient()->getIdentifier());

		$eUser = \user\UserLib::getById($authCodeEntity->getUserIdentifier());

		$eAuthCode = new AuthCode([
			'code' => $authCodeEntity->getIdentifier(),
			'client' => $eClient,
			'user' => $eUser,
			// L'application officielle sert la personne dans toutes ses structures, et chaque appel nomme la sienne
			'reference' => $eClient['isOfficial'] ? NULL : ApiSetting::getReference(),
			'scopes' => array_map(fn($eScope) => $eScope->getIdentifier(), $authCodeEntity->getScopes()),
			'redirectUri' => $authCodeEntity->getRedirectUri() ?? '',
			'expiryDateTime' => $authCodeEntity->getExpiryDateTime()->format('Y-m-d H:i:s'),
		]);

		AuthCode::model()->insert($eAuthCode);

		// league ne persiste un code qu'une fois le consentement donné : c'est le geste d'autorisation. L'application
		// officielle ne demande aucun consentement et n'entre dans aucune structure, il n'y a rien à inscrire au registre.
		if($eClient['isOfficial'] === FALSE) {
			self::notify('applicationAuthorize', $eClient, $eAuthCode['reference'], $eAuthCode['scopes']);
		}

	}

	public function revokeAuthCode(string $codeId): void {

		AuthCode::model()->whereCode($codeId)->update(['revoked' => TRUE]);

	}

	public function isAuthCodeRevoked(string $codeId): bool {

		// Le contrôle prend le code : league ne le révoque qu'après avoir émis le jeton (`revokeAuthCode()`), et deux
		// échanges simultanés le liraient tous deux libre. L'UPDATE conditionnel n'aboutit qu'une fois. league ne vérifie
		// qu'ensuite que le code appartient au client qui le présente : sans la borne au client résolu, n'importe qui
		// détenant le code d'une autre personne le brûlerait sous l'identifiant d'un client public.
		$eClient = self::$eClientPending ?? new Client();

		if($eClient->empty()) {
			return TRUE;
		}

		$affected = AuthCode::model()
			->whereCode($codeId)
			->whereClient($eClient)
			->whereRevoked(FALSE)
			->update(['revoked' => TRUE]);

		if($affected === 0) {
			return TRUE;
		}

		$eAuthCode = AuthCode::model()
			->select(AuthCode::getSelection() + [
				'client' => ['isOfficial']
			])
			->whereCode($codeId)
			->get();

		// Relais vers AccessTokenRepositoryLib::persistNewAccessToken(), appelé juste après par league
		// pour le même échange : league ne transmet jamais l'AuthCode d'origine à cette méthode. Le code
		// de l'application officielle n'a pas de référence à transmettre.
		if(
			$eAuthCode->notEmpty() and
			$eAuthCode['client']['isOfficial'] === FALSE
		) {
			AccessTokenRepositoryLib::setPendingReference($eAuthCode['reference']);
		}

		return FALSE;

	}

}
?>
