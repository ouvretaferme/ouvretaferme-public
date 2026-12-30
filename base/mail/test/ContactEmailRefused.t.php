<?php
namespace mail;

/**
 * L'adresse d'un contact arrive de pages ouvertes sans compte : l'inscription à l'infolettre et le site d'une structure.
 * Une adresse refusée donne sa phrase quelle que soit la forme reçue : une liste (`email[]=x`) ne se cite pas, et la page
 * finissait en erreur au moment d'écrire le refus.
 *
 * Lancement : dev/test package=mail file=ContactEmailRefused
 */
class ContactEmailRefusedTest extends \Test {

	public function testTextIsQuotedAndEscaped(): void {
		$this->assertEquals('L\'adresse e-mail <b>&lt;i&gt;x</b> est invalide', $this->refuse('<i>x'));
	}

	public function testListIsRefusedWithoutBeingQuoted(): void {

		$this->assertEquals('Cette adresse e-mail est invalide', $this->refuse(['x']));
		$this->assertEquals('Cette adresse e-mail est invalide', $this->refuse(['a' => ['b' => 'c']]));

	}

	private function refuse(mixed $email): string {

		$fw = new \FailWatch();

		new Contact()->build(['email'], ['email' => $email], new \PropertyList('create'));

		$this->assertTrue($fw->has('Contact::email.check'), 'l\'adresse est refusée');

		return $fw->format()[0][1] ?? '';

	}

}
?>
