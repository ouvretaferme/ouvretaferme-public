<?php
namespace user;

/**
 * Drop a user
 */
class DropLib {

	use \Notifiable;

	/**
	 * Ce qui s'efface d'un compte à sa fermeture (décidé le 2026-12-29 pour le SIRET). Son nom et son prénom partent aussi
	 * (`forgetName()`).
	 */
	const PROPERTIES_ERASED = [
		'email', 'birthDate', 'sex', 'phone', 'legalName', 'siret', 'vignette',
		'invoiceCountry', 'invoiceStreet1', 'invoiceStreet2', 'invoicePostcode', 'invoiceCity',
		'deliveryCountry', 'deliveryStreet1', 'deliveryStreet2', 'deliveryPostcode', 'deliveryCity'
	];

	/**
	 * Envoie au compte le code qui confirme la demande de suppression (`MailCodeLib`), à la place d'une connexion
	 * récente : le code prouve que celui qui demande lit aussi la boite du compte.
	 */
	public static function sendCloseCode(User $eUser): MailCode {

		$eUser->expects(['id', 'email']);

		return MailCodeLib::open($eUser, MailCode::CLOSE, NULL, NULL, fn(string $code) => DropUi::getCodeMail($eUser, $code));

	}

	public static function getCloseCode(User $eUser): MailCode {
		return MailCodeLib::getPending($eUser, MailCode::CLOSE, NULL);
	}

	/**
	 * Demande la suppression du compte, sur le code reçu par e-mail. Le compte sort d'abord du planning de chaque
	 * structure où il l'est encore (décidé le 03/12) : une structure qui refuse le garde, et la demande ne s'écrit
	 * pas. Les sorties déjà jouées restent, et une annulation ne les défait pas.
	 *
	 * La demande ne s'écrit que sur un compte sans demande en cours : un second envoi ne la repousse pas, et ne se
	 * prend jamais pour une annulation.
	 *
	 * Les clés d'API de la personne et les accès des applications qu'elle a autorisées tombent avec la demande (décidé
	 * le 2026-12-25), et une annulation ne les rend pas. L'accès de l'application officielle reste : il suit la
	 * connexion, permise pendant le délai.
	 */
	public static function requestClose(User $eUser, ?string $code): bool {

		$eUser->expects(['id', 'email']);

		$eMailCode = self::getCloseCode($eUser);

		if($eMailCode->empty()) {
			return MailCode::fail('expired');
		}

		if(MailCodeLib::verify($eMailCode, $code) === FALSE) {
			return FALSE;
		}

		$cStructureRefused = \hr\TeammateLib::leaveByUser($eUser);

		if($cStructureRefused->notEmpty()) {
			return User::fail('closePlanning', [$cStructureRefused]);
		}

		$hasApiAccess = \api\AccessTokenLib::existsByUser($eUser);

		User::model()->beginTransaction();

			$isRequested = self::writeDeletedAt($eUser, User::model()->now('datetime', UserSetting::CLOSE_TIMEOUT.' DAY'));

			if($isRequested) {
				\structure\MemberLib::revokeApiKeysByUser($eUser);
			}

		User::model()->commit();

		if($isRequested === FALSE) {
			return User::fail('closeRequested');
		}

		\session\SessionLib::set('userDeletedAt', $eUser['deletedAt']);

		if($eUser['email'] !== NULL) {
			self::notify('close', $eUser, $hasApiAccess);
		}

		return TRUE;

	}

	/**
	 * Annule une demande de suppression en cours, sans code : elle ne détruit rien. Un e-mail le dit au compte, seule
	 * trace d'une annulation faite par quelqu'un d'autre qui tiendrait sa session.
	 */
	public static function cancelClose(User $eUser): bool {

		$eUser->expects(['id', 'email']);

		if(self::writeDeletedAt($eUser, NULL) === FALSE) {
			return User::fail('closeNotRequested');
		}

		\session\SessionLib::set('userDeletedAt', NULL);

		EmailLib::sendCloseCanceled($eUser);

		return TRUE;

	}

	/**
	 * Pose ou retire la demande, sur la seule ligne du compte et seulement si elle bascule : poser exige qu'aucune ne
	 * coure, retirer qu'une coure. Rien d'écrit rend faux, ce qui écarte un second onglet sans rien toucher.
	 */
	private static function writeDeletedAt(User $eUser, ?string $deletedAt): bool {

		$eUser['deletedAt'] = $deletedAt;

		$mUser = User::model()->select('deletedAt');

		if($deletedAt === NULL) {
			$mUser->whereDeletedAt('!=', NULL);
		} else {
			$mUser->whereDeletedAt(NULL);
		}

		$affected = $mUser->update($eUser);

		return ($affected > 0);

	}

	/**
	 * Ferme les comptes dont le délai est échu.
	 */
	public static function closeExpired(): void {

		$cUser = self::getExpired()
			->select(['id'])
			->recordset()
			->getCollection();

		self::closeExpiredCollection($cUser);

	}

	/**
	 * Un compte dont la fermeture lève n'arrête pas les suivants : la liste se relit dans le même ordre à chaque passage,
	 * et ceux d'après resteraient ouverts tant que l'erreur dure. Le passage suivant le reprend.
	 */
	public static function closeExpiredCollection(iterable $cUser): void {

		foreach($cUser as $eUser) {
			\structure\StructureLib::runIsolated('Fermeture du compte #'.$eUser['id'], fn() => self::closeExpiredUser($eUser));
		}

	}

	/**
	 * Le compte se relit sous verrou avant d'être fermé : une demande retirée depuis la lecture de la liste le garde
	 * ouvert.
	 */
	private static function closeExpiredUser(User $eUser): void {

		User::model()->beginTransaction();

			$eUserLocked = self::getExpired()
				->select(['id', 'visibility'])
				->whereId($eUser)
				->option('for-update')
				->get();

			// Remis au planning pendant le délai, le compte en sort comme à la demande ; une structure qui refuse le
			// garde ouvert jusqu'au passage suivant.
			if(
				$eUserLocked->notEmpty() and
				\hr\TeammateLib::leaveByUser($eUserLocked)->empty()
			) {
				self::closeNow($eUserLocked);
			}

		User::model()->commit();

	}

	private static function getExpired(): UserModel {

		return new UserModel()
			->where('deletedAt IS NOT NULL AND deletedAt < NOW()')
			->whereStatus('!=', User::CLOSED);

	}

	/**
	 * Close now a user
	 * For admin purpose only
	 *
	 */
	public static function closeNow(User $eUser) {

		$eUser->expects(['id', 'visibility']);

		self::notify('dropClose', $eUser);

		User::model()->beginTransaction();

		self::deleteImages($eUser);

		// Sans `UserLib::update()` : elle recopie le compte sur ses fiches client, que chaque structure garde
		User::model()
			->update($eUser, array_fill_keys(self::PROPERTIES_ERASED, NULL) + self::forgetName($eUser) + [
				'deletedAt' => new \Sql('NOW()'),
				'status' => User::CLOSED
			]);

		// Les sessions se ferment quelle que soit la visibilité : un compte privé peut en avoir une,
		// ouverte par une prise d'identité
		\session\SessionLib::killByUser($eUser);

		\api\AccessTokenLib::revokeOfficialByUsers([$eUser]);

		// Une demande de suppression les a déjà coupées (`requestClose()`), mais une clé se crée encore pendant le délai
		\structure\MemberLib::revokeApiKeysByUser($eUser);

		// Pas dès la demande de suppression : elle s'annule, et les structures qui se servent de l'application
		// devraient l'autoriser de nouveau
		BanLib::disableClients($eUser);

		if($eUser['visibility'] === User::PUBLIC) {

			UserAuth::model()
				->whereUser($eUser)
				->update([
					'user' => NULL,
					'userArchive' => $eUser,
					'login' => NULL,
					'password' => NULL,
					'passwordHash' => NULL,
					'hashExpirationDate' => NULL
				]);

		}

		User::model()->commit();

	}

	/**
	 * Le nom est obligatoire : un libellé le remplace. Une personne sans compte, inscrite par une structure dans son équipe,
	 * garde le sien, que cette structure a saisi et que son temps de travail passé affiche.
	 */
	private static function forgetName(User $eUser): array {

		if($eUser['visibility'] === User::PRIVATE) {
			return [];
		}

		return [
			'firstName' => NULL,
			'lastName' => DropUi::getForgottenName()
		];

	}

	/**
	 * L'avatar, ses modèles téléversés et la photo de profil, que l'avatar pouvait avoir mise de côté : sa suppression la
	 * remet d'abord sur `User.vignette`.
	 */
	private static function deleteImages(User $eUser): void {

		$eUserAvatar = UserAvatarLib::getByUser($eUser);

		if($eUserAvatar->notEmpty()) {
			UserAvatarLib::delete($eUserAvatar);
		}

		// Un envoi peut rester sans avatar qui le montre
		UserAvatarUploadLib::withdrawFiles($eUser);

		User::model()->reloadForUpdate($eUser, ['vignette']);

		if($eUser['vignette'] !== NULL) {
			new \media\UserVignetteLib()->deleteByHash(substr($eUser['vignette'], 0, 20));
		}

		User::model()->afterCommit(NULL, fn() => \media\MediaLib::deleteFiles());

	}

	/**
	 * Delete a user from the database
	 *
	 */
	public static function delete(User $eUser) {

		self::notify('dropDelete', $eUser);

		TosLib::deleteByUser($eUser);

		UserAuth::model()
			->whereUser($eUser)
			->delete();

		User::model()->delete($eUser);

	}

}
?>
