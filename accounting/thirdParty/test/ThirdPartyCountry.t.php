<?php
namespace thirdParty;

/**
 * Le pays d'un tiers et celui des clients qui lui sont rattachés.
 *
 * Le formulaire de modification du tiers affiche le champ « Pays » comme celui de la création
 * (`ThirdPartyUi::getFormGroups()`) : la route `doUpdate` écrit la valeur postée, par la liste de
 * `ThirdPartyLib::getPropertiesUpdate()` que `ThirdPartyPage` lui donne, et refuse un pays qui n'existe pas. L'API ne
 * la reçoit pas : un corps PUT sans `country` serait sinon refusé (`ThirdPartyApi.t.php`).
 *
 * Le panneau de rattachement d'un client affiche le pays de chaque client déjà rattaché, celui de facturation
 * (`selling\Customer::getCountry()`), par son nom : `ThirdPartyLib::getCustomersByThirdParty()` le lui charge.
 *
 * Lancement : dev/test package=thirdParty file=ThirdPartyCountry
 */
class ThirdPartyCountryTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F2;

	const AUTHOR = 'decor.f2.admin@example.org';

	public function testTheUpdateFormWritesTheCountry(): void {

		$eThirdParty = $this->createThirdParty('Tiers du pays '.uniqid(), 'FR');

		$eCountry = \user\CountryLib::getByCode('BE');

		$this->assertEquals(\ReloadAction::class, $this->executePage('thirdParty/:doUpdate', [
			'id' => $eThirdParty['id'],
			'name' => $eThirdParty['name'],
			'country' => $eCountry['id'],
		]), 'la modification du tiers est enregistrée');

		$this->assertEquals($eCountry['id'], ThirdPartyLib::getById($eThirdParty['id'])['country']['id'], 'le pays posté par le formulaire est écrit');

		$this->assertFalse(in_array('country', ThirdPartyLib::getPropertiesUpdate('api'), TRUE), 'l\'API ne le reçoit pas');

	}

	public function testTheUpdateFormRefusesAnUnknownCountry(): void {

		$eThirdParty = $this->createThirdParty('Tiers du pays inconnu '.uniqid(), 'FR');

		$countryUnknown = 999999;

		if($this->assertDecorPresent(\user\Country::model()->whereId($countryUnknown)->exists() === FALSE, 'aucun pays ne porte l\'id '.$countryUnknown) === FALSE) {
			return;
		}

		$this->assertEquals(\FailAction::class.' '.ThirdParty::class.'::country.check', $this->executePage('thirdParty/:doUpdate', [
			'id' => $eThirdParty['id'],
			'name' => $eThirdParty['name'],
			'country' => $countryUnknown,
		]), 'un pays qui n\'existe pas est refusé');

		$this->assertEquals(\user\CountryLib::getByCode('FR')['id'], ThirdPartyLib::getById($eThirdParty['id'])['country']['id'], 'refusé, le pays reste l\'ancien');

		$this->assertEquals(\ReloadAction::class, $this->executePage('thirdParty/:doUpdate', [
			'id' => $eThirdParty['id'],
			'name' => $eThirdParty['name'],
			'country' => '',
		]), 'le pays reste facultatif');

		$this->assertTrue(ThirdPartyLib::getById($eThirdParty['id'])['country']->empty(), 'et se retire');

	}

	public function testTheAttachPanelReceivesTheCustomerCountryName(): void {

		$eThirdParty = $this->createThirdParty('Tiers des clients '.uniqid(), 'FR');

		$eCustomer = new \selling\Customer([
			'structure' => $this->eStructure,
			'type' => \selling\Customer::PRO,
			'destination' => \selling\Customer::INDIVIDUAL,
			'commercialName' => 'Client rattaché '.uniqid(),
			'email' => 'third-party-country-'.uniqid().'@example.org',
			'siret' => NULL,
			'invoiceCountry' => \user\CountryLib::getByCode('DE'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
			'thirdParty' => $eThirdParty,
		]);

		// Sans build() : le formulaire client exige l'adresse et le contact, que le panneau ne lit pas
		\selling\CustomerLib::create($eCustomer);

		$eThirdParty['cCustomer'] = ThirdPartyLib::getCustomersByThirdParty($eThirdParty);

		$this->assertEquals(1, $eThirdParty['cCustomer']->count(), 'contrôle du décor : le client est rattaché au tiers');

		$eCustomerLinked = $eThirdParty['cCustomer']->first();

		$this->assertEquals('Allemagne', $eCustomerLinked->getCountry()['name'], 'le panneau reçoit le nom du pays de facturation du client');
		$this->assertEquals('France', $eCustomerLinked['deliveryCountry']['name'], 'et celui du pays de livraison, qu\'il lit à défaut');

	}

	private function createThirdParty(string $name, string $country): ThirdParty {

		$eThirdParty = new ThirdParty([
			'structure' => $this->eStructure,
			'name' => $name,
			'country' => \user\CountryLib::getByCode($country),
		]);

		// Sans build() : le décor veut son pays tel quel, que le formulaire de création vérifierait comme un autre
		ThirdPartyLib::create($eThirdParty);

		return ThirdPartyLib::getById($eThirdParty['id']);

	}

	private function executePage(string $path, array $input): string {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()->select(\user\User::getSelection())->whereEmail(self::AUTHOR)->get());

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'POST');

		$input = array_map(strval(...), $input);

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [[], $input, $input + ['structure' => (string)static::STRUCTURE]];

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, $path), new \stdClass());
			return 'aucune action';
		} catch(\FailAction $action) {
			$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action);
			return \FailAction::class.' '.(is_string($fail) ? $fail : $fail->getLast());
		} catch(\Action $action) {
			return get_class($action);
		} catch(\Throwable $exception) {
			return get_class($exception).' '.$exception->getMessage();
		} finally {
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
			\user\ConnectionLib::setOnline($eUserInitial);
		}

	}

}
?>
