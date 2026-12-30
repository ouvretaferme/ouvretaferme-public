<?php
namespace user;

/**
 * Le prénom et le nom du compte, que la communauté affiche quand le membre n'a pas choisi de nom, refusent les
 * caractères invisibles et ceux qui retournent le sens d'écriture, comme le nom de la communauté.
 *
 * Sans écriture en base : seule la construction de l'élément est jugée.
 *
 * Lancement : dev/test package=user file=UserNameInvisible
 */
class UserNameInvisibleTest extends \Test {

	private function build(string $firstName, string $lastName): \FailWatch {

		$fw = new \FailWatch();

		$eUser = new User([
			'visibility' => User::PUBLIC
		]);

		$eUser->build(['firstName', 'lastName'], [
			'firstName' => $firstName,
			'lastName' => $lastName
		]);

		return $fw;

	}

	public function testNameWithoutInvisibleIsAccepted(): void {

		$this->assertTrue($this->build('Élodie', "D'Artagnan 🌱")->ok(), 'un nom accentué, avec apostrophe et émoji, passe');

	}

	public function testInvisibleFirstNameIsRefused(): void {

		$fw = $this->build("\u{3164}", 'Martin');

		$this->assertTrue($fw->has('User::firstName.invisible'), 'un prénom fait d\'un caractère de remplissage est refusé');

	}

	public function testBidiLastNameIsRefused(): void {

		$fw = $this->build('Rose', "Martin\u{202E}niloP");

		$this->assertTrue($fw->has('User::lastName.invisible'), 'un nom qui retourne le sens d\'écriture est refusé');

		$fw = $this->build('Rose', "Mar\u{2063}tin");

		$this->assertTrue($fw->has('User::lastName.invisible'), 'un nom qui porte un séparateur invisible est refusé');

	}

}
