<?php
namespace mail;

/**
 * L'inscription à l'infolettre vient de formulaires sans compte, celui du site d'une structure
 * (`/public/{domain}/:doNewsletter`) et celui de l'infolettre du produit (`mail/contact:doNewsletter`).
 * Elle inscrit une adresse nouvelle, mais ne relève pas le refus d'une adresse désabonnée : sans cela,
 * n'importe qui la réabonnait en la tapant.
 *
 * La structure de l'infolettre du produit n'envoie aucun e-mail à l'inscription, ce qui laisse le cas
 * sans envoi. Une installation sans infolettre n'a pas cette structure : la règle se joue alors sur
 * l'écriture que l'inscription appelle en premier, sur une ferme du décor. Tout se joue en
 * transaction annulée par tearDown(), la base de dev étant partagée.
 *
 * Lancement : dev/test package=mail file=NewsletterResubscribe
 */
class NewsletterResubscribeTest extends \dev\TransactionTest {

	protected \structure\Structure $eStructure;

	public function init(): void {

		$this->eStructure = \structure\StructureLib::getById(MailSetting::NEWSLETTER_STRUCTURE ?? \structure\FixtureLib::F1);

	}

	protected function getTransactionModel(): \ModuleModel {
		return Contact::model();
	}

	public function testUnsubscribedStaysUnsubscribed(): void {

		$email = 'newsletter-'.uniqid().'@example.org';

		ContactLib::updateOptInByEmail($this->eStructure, $email, TRUE);
		ContactLib::updateOptInByEmail($this->eStructure, $email, FALSE);

		$this->assertFalse($this->getContact($email)['optIn'], 'témoin : l\'adresse s\'est désabonnée');

		ContactLib::registerNewsletter(new Contact([
			'structure' => $this->eStructure,
			'email' => $email,
		]));

		$eContact = $this->getContact($email);

		$this->assertFalse($eContact['optIn'], 'le formulaire ne la réabonne pas');
		$this->assertFalse($eContact['newsletter'], 'ni à l\'infolettre');

	}

	public function testNewAddressIsRegistered(): void {

		$email = 'newsletter-'.uniqid().'@example.org';

		$this->register($email);

		$eContact = $this->getContact($email);

		$this->assertTrue($eContact['optIn'], 'une adresse nouvelle s\'inscrit');
		$this->assertTrue($eContact['newsletter'], 'à l\'infolettre');

	}

	private function register(string $email): void {

		if(MailSetting::NEWSLETTER_STRUCTURE === NULL) {
			ContactLib::registerOptIn($this->eStructure, $email, TRUE);
			return;
		}

		ContactLib::registerNewsletter(new Contact([
			'structure' => $this->eStructure,
			'email' => $email,
		]));

	}

	private function getContact(string $email): Contact {

		return Contact::model()
			->select(['optIn', 'newsletter'])
			->whereStructure($this->eStructure)
			->whereEmail($email)
			->get();

	}

}
?>
