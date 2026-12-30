<?php
namespace user;

/**
 * Le nouveau mot de passe tel que la personne le choisit : le lien se prend dans l'e-mail enregistré, et l'envoi dans le
 * formulaire que la page rend.
 *
 * Un trait, pour les tests qui n'ont pas le même parent. Il vit hors d'un `.t.php`, que le lanceur instancierait
 * (`TestLib::browse()`) : chaque fichier qui en fait `use` le charge d'abord par `require_once`.
 */
trait ResetLinkFixture {

	private array $devSendOnlyInitial;

	/** L'e-mail s'enregistre pour ces seules adresses, et le fournisseur n'est jamais appelé. */
	protected function openMails(array $emails): void {

		$this->devSendOnlyInitial = \mail\MailSetting::$devSendOnly;

		\mail\MailSetting::$devSendOnly = $emails;
		\util\CurlLib::setLocked(TRUE);

	}

	protected function closeMails(): void {

		\util\CurlLib::setLocked(FALSE);
		\mail\MailSetting::$devSendOnly = $this->devSendOnlyInitial;

	}

	/** Ce que porte l'adresse du lien vers `$path`, dans le dernier e-mail reçu par `$email`. */
	protected function getMailLink(string $email, string $path): array {

		$eEmail = \mail\Email::model()
			->select('html')
			->whereTo($email)
			->sort(['id' => SORT_DESC])
			->get();

		if($this->assertTrue($eEmail->notEmpty(), 'un e-mail est parti vers '.$email) === FALSE) {
			return [];
		}

		$links = [];

		foreach(\Dom\HTMLDocument::createFromString($eEmail['html'], LIBXML_NOERROR)->querySelectorAll('a[href]') as $link) {

			if(str_starts_with($link->getAttribute('href'), $path.'?')) {
				$links[] = $link->getAttribute('href');
			}

		}

		$this->assertEquals(1, count($links), 'l\'e-mail porte un lien vers '.$path);

		return $this->getQuery($links[0] ?? '');

	}

	protected function getQuery(string $url): array {

		parse_str((string)parse_url($url, PHP_URL_QUERY), $query);

		return $query;

	}

	/** Les champs cachés du formulaire du nouveau mot de passe, tels que le navigateur les enverrait. */
	protected function getResetInput(string $html): array {

		$form = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('form[data-ajax-form="/user/forgotten:doReset"]');

		if($this->assertTrue($form !== NULL, 'la page porte le formulaire du nouveau mot de passe') === FALSE) {
			return [];
		}

		$input = [];

		foreach($form->querySelectorAll('input[type="hidden"]') as $field) {
			$input[$field->getAttribute('name')] = $field->getAttribute('value') ?? '';
		}

		return $input;

	}

}
?>
