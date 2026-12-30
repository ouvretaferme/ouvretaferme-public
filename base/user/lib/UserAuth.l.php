<?php
namespace user;

/**
 * Le secret par lequel un compte se connecte.
 */
class UserAuthLib extends UserAuthCrud {

	/**
	 * Un mot de passe haché à un coût antérieur prend celui du jour, sauf s'il vient d'être changé.
	 */
	public static function rehash(UserAuth $eUserAuth, string $password): void {

		$eUserAuth->expects(['id', 'password']);

		if(password_needs_rehash($eUserAuth['password'], PASSWORD_DEFAULT) === FALSE) {
			return;
		}

		UserAuth::model()
			->wherePassword($eUserAuth['password'])
			->update($eUserAuth, [
				'password' => password_hash($password, PASSWORD_DEFAULT)
			]);

	}

}
?>
