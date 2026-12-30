<?php
namespace user;

/**
 * L'adresse d'un compte change pendant que le lien reçu à l'ancienne s'ouvre.
 *
 * `SignUpLib::updateEmail()` tient la ligne du compte jusqu'à la fin de sa transaction : le lien se lit encore avec
 * l'ancienne adresse, et son écriture attend. Une écriture bornée au seul compte vérifierait alors l'adresse nouvelle,
 * qui peut être celle d'un tiers. Deux connexions, donc un compte validé en base, que `tearDown()` retire.
 *
 * Lancement : dev/test package=user file=EmailHashRace
 */
class EmailHashRaceTest extends \Test {

	private User $eUser;

	public function setUp(): void {

		$this->eUser = new User([
			'lastName' => 'Vérification',
			'email' => 'verification-'.uniqid().'@example.org',
			'verified' => FALSE,
		]);

		User::model()->insert($this->eUser);

	}

	public function tearDown(): void {
		User::model()->delete($this->eUser);
	}

	public function testAddressChangedDuringTheClickIsNotVerified(): void {

		$hash = EmailLib::computeHash($this->eUser);
		$email = 'verification-'.uniqid().'@example.org';

		$programChange = $this->startLime('\\user\\User::model()->beginTransaction();'
			.'\\user\\User::model()->whereId('.$this->eUser['id'].')->update(["email" => "'.$email.'", "verified" => FALSE]);'
			.'fwrite(STDOUT, "READY\n");'
			.'fgets(STDIN);'
			.'\\user\\User::model()->commit();');

		$this->assertEquals('READY', $programChange->readLine(), 'le changement d\'adresse est écrit, pas encore validé');

		$programClick = $this->startLime('$fw = new \\FailWatch();'
			.'fwrite(STDOUT, "READY\n");'
			.'$t = microtime(TRUE);'
			.'\\user\\EmailLib::validate("'.$hash.'");'
			.'fwrite(STDOUT, "WAIT:".(microtime(TRUE) - $t).":".$fw->getLast()."\n");');

		$this->assertEquals('READY', $programClick->readLine(), 'le lien s\'ouvre');

		sleep(2);

		// Fermer l'entrée du premier processus est l'ordre de valider
		$programChange->finish();

		$result = $programClick->finish();
		$output = $result['output'].$result['errors'];

		$this->assertTrue(preg_match('/WAIT:([0-9.]+):(.*)/', $output, $match) === 1, 'le clic a rendu son attente : '.$output);
		$this->assertTrue((float)($match[1] ?? 0) > 1, 'il a attendu la fin du changement, les deux se sont donc croisés');
		$this->assertEquals('user\\User::invalidHash', trim($match[2] ?? ''), 'le lien de l\'ancienne adresse est refusé');

		$eUser = UserLib::getById($this->eUser['id'], ['id', 'email', 'verified']);

		$this->assertEquals($email, $eUser['email'], 'l\'adresse a changé');
		$this->assertFalse($eUser['verified'], 'elle n\'est pas vérifiée pour autant');

	}

}
?>
