<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * « Facturer un client » sans client : la croix qui vide le champ envoie le formulaire, comme le choix d'un client, et
 * le formulaire se rouvre au lieu d'une page introuvable. Les champs envoyés sont ceux que l'écran rend, lus dans son
 * HTML.
 *
 * Lancement : dev/test package=selling file=InvoiceCustomerForm
 */
class InvoiceCustomerFormTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new InvoiceModel();
	}

	/** Les champs du formulaire et leur valeur, tels que le navigateur les envoie sans rien y saisir. */
	private function getFields(\Panel $panel): array {

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$panel->body.'</body>', LIBXML_NOERROR);
		$fields = [];

		foreach($document->querySelectorAll('form [name]') as $field) {
			$fields[$field->getAttribute('name')] = $field->getAttribute('value') ?? '';
		}

		return $fields;

	}

	private function submit(array $input, string $email = 'decor.f1.admin@example.org'): object {
		return $this->replayPage('selling/invoice', 'createCollection', 'GET', \user\UserLib::getByEmail($email), $input);
	}

	private function readView(object $action): string {

		if($action instanceof \ViewAction === FALSE) {
			return $this->describeThrown($action);
		}

		return new \ReflectionProperty(\ViewAction::class, 'path')->getValue($action) ?? '';

	}

	public function testEmptyCustomerReopensTheForm(): void {

		$fields = $this->getFields(new InvoiceUi()->createCustomer($this->eStructure));

		$this->assertTrue(array_any(array_keys($fields), fn($field) => str_starts_with($field, 'autocomplete-')), 'témoin, les champs lus sont ceux du choix du client : '.json_encode($fields));
		$this->assertFalse(array_key_exists('customer', $fields), 'témoin, aucun client n\'est choisi');

		foreach(['vidé par la croix' => ['customer' => ''], 'jamais choisi' => []] as $case => $customer) {

			$action = $this->submit($customer + $fields);

			$this->assertEquals(':createCustomer', $this->readView($action), $case);
			$this->assertTrue($this->eStructure->is(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->eStructure), $case.', pour la même structure');

		}

	}

	/** Le client choisi, les ventes à facturer s'affichent, comme avant. */
	public function testChosenCustomerGoesOn(): void {

		$fields = $this->getFields(new InvoiceUi()->createCustomer($this->eStructure));

		$action = $this->submit(['customer' => (string)$this->getCustomer()['id']] + $fields);

		$this->assertEquals('', $this->readView($action), 'la page des ventes du client');

	}

	/** Qui ne gère pas les ventes n'ouvre pas le formulaire, même en envoyant la structure. */
	public function testObserverIsRefused(): void {

		$action = $this->submit(['customer' => '', 'structure' => (string)$this->eStructure['id']], 'decor.f1.observateur@example.org');

		$this->assertFalse($action instanceof \ViewAction, $this->describeThrown($action));

	}

}
