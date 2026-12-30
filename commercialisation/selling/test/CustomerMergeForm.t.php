<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le formulaire qui compose la fiche finale d'une fusion (`selling/customer:mergeCompose`) : chaque paramètre qui diffère
 * propose la valeur de chaque fiche, une seule cochée, et la valeur choisie est celle que garde la fiche finale.
 *
 * Les deux clients sont semés dans la transaction de la méthode, annulée au `tearDown()`. Ce que la fusion déplace est
 * éprouvé par `CustomerMerge`.
 *
 * Lancement : dev/test package=selling file=CustomerMergeForm
 */
class CustomerMergeFormTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new CustomerModel();
	}

	public function testTheChosenValueIsTheOneKept(): void {

		$eCustomerKept = $this->createCustomer('zz Brasserie du Val', 'zz.kept-'.uniqid().'@example.org', '0639981201');
		$eCustomerMerged = $this->createCustomer('zz Brasserie <Val>', 'zz.merged-'.uniqid().'@example.org', '0639981202');

		$choices = $this->getChoices($eCustomerKept, $eCustomerMerged);

		foreach(['commercialName', 'email', 'phone'] as $property) {

			if($this->assertEquals([$eCustomerKept['id'], $eCustomerMerged['id']], array_column($choices[$property] ?? [], 'value'), $property.' : la fiche conservée puis la fiche absorbée') === FALSE) {
				return;
			}

			$this->assertEquals([TRUE, FALSE], array_column($choices[$property], 'checked'), $property.' : la valeur de la fiche conservée est cochée');
			// Le libellé entoure le bouton rond : toucher la valeur la choisit
			$this->assertEquals([$eCustomerKept[$property], $eCustomerMerged[$property]], array_column($choices[$property], 'label'), $property.' : chaque bouton porte la valeur de sa fiche, entière');

		}

		$posted = array_map(fn(array $radios) => (string)current(array_filter($radios, fn(array $radio) => $radio['checked']))['value'], $choices);
		$posted['email'] = (string)$eCustomerMerged['id'];

		$thrown = $this->replayPage('selling/customer', 'doMerge', 'POST', $this->getAdmin(), [
			'id' => (string)$eCustomerMerged['id'],
			'kept' => (string)$eCustomerKept['id'],
			'merge' => $posted,
		]);

		if($this->assertTrue($thrown instanceof \RedirectAction, 'la fusion est faite : '.$this->describeThrown($thrown)) === FALSE) {
			return;
		}

		$eCustomerFinal = Customer::model()
			->select('commercialName', 'email', 'phone')
			->whereId($eCustomerKept['id'])
			->get();

		$this->assertEquals($eCustomerMerged['email'], $eCustomerFinal['email'], 'l\'adresse choisie sur la fiche absorbée');
		$this->assertEquals($eCustomerKept['commercialName'], $eCustomerFinal['commercialName'], 'le nom laissé coché');
		$this->assertEquals($eCustomerKept['phone'], $eCustomerFinal['phone'], 'le téléphone laissé coché');

	}

	/** Pour chaque paramètre du formulaire rendu, ses boutons ronds dans l'ordre, avec le texte du libellé qui les entoure. */
	private function getChoices(Customer $eCustomerKept, Customer $eCustomerMerged): array {

		$thrown = $this->replayPage('selling/customer', 'mergeCompose', 'GET', $this->getAdmin(), ['id' => (string)$eCustomerMerged['id'], 'kept' => (string)$eCustomerKept['id']]);

		if($thrown instanceof \ViewAction === FALSE) {
			throw new \Exception('Le formulaire ne s\'ouvre pas : '.$this->describeThrown($thrown));
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);
		$body = new CustomerMergeUi()->mergeCompose($data->eCustomerKept, $data->e, $data->differences, $data->checked, $data->cPaymentMethod, $data->cCustomerGroup)->body;

		$choices = [];

		foreach(\Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$body, LIBXML_NOERROR)->querySelectorAll('input[type="radio"]') as $input) {

			preg_match('/^merge\[(\w+)\]$/', $input->getAttribute('name'), $match);

			$choices[$match[1]][] = [
				'value' => (int)$input->getAttribute('value'),
				'checked' => $input->hasAttribute('checked'),
				'label' => $input->closest('label')?->textContent,
			];

		}

		return $choices;

	}

	private function createCustomer(string $name, string $email, string $phone): Customer {

		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRO,
			'destination' => NULL,
			'commercialName' => $name,
			'email' => $email,
			'phone' => $phone,
			'invoiceCountry' => $this->eStructure['legalCountry'],
			'deliveryCountry' => $this->eStructure['legalCountry'],
			'user' => new \user\User(),
		]);

		// Sans build() : il vérifierait la saisie d'un client, que ce test n'éprouve pas
		CustomerLib::create($eCustomer);

		return $eCustomer;

	}

}
?>
