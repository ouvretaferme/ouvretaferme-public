<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le clavier que le téléphone ouvre sur chaque champ d'un client : le pavé téléphonique pour un numéro de téléphone, le
 * pavé numérique pour un SIRET, et les lettres pour un code postal, que d'autres pays écrivent avec des lettres.
 *
 * Lancement : dev/test package=selling file=CustomerKeyboard
 */
class CustomerKeyboardTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new CustomerModel();
	}

	public function testEachFieldOpensItsKeyboard(): void {

		$thrown = $this->replayPage('selling/customer', 'create', 'GET', $this->getAdmin(), ['structure' => (string)$this->eStructure['id'], 'type' => Customer::PRO]);

		if($this->assertTrue($thrown instanceof \ViewAction, 'le formulaire s\'ouvre : '.$this->describeThrown($thrown)) === FALSE) {
			return;
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);
		$body = new CustomerUi()->create($data->e, $data->eDocument, $data->origin)->body;
		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$body, LIBXML_NOERROR);

		foreach([
			'phone' => 'tel',
			'siret' => 'numeric',
			'deliveryPostcode' => NULL,
		] as $name => $keyboard) {

			$input = $document->querySelector('input[name="'.$name.'"]');

			if($this->assertTrue($input !== NULL, 'le formulaire demande '.$name)) {
				$this->assertEquals($keyboard, $input->getAttribute('inputmode'), 'le clavier de '.$name);
			}

		}

	}

}
?>
