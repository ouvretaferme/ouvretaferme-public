<?php
namespace quotation;

/**
 * La région de comparaison dans les réglages des relevés d'un réseau.
 *
 * Elle ne règle que l'onglet Régions d'une collecte, ouvert aux comptes de
 * `QuotationSetting::hasRegionComparison()`. Un compte qui n'a pas l'onglet ne la voit pas : son
 * enregistrement laisse la région du réseau en place, et celle qu'il posterait à la main n'est pas
 * écrite. Le compte qui a l'onglet la règle et la retire.
 *
 * Le second cas passe par le Lib et non par la page : les comptes de l'onglet sont ceux de
 * personnes réelles, qu'aucun décor ne connecte.
 *
 * Décor : `CommunityDecorTest`.
 *
 * Lancement : dev/test package=quotation file=CommunitySettings
 */
class CommunitySettingsTest extends CommunityDecorTest {

	public function testRegionStaysWithoutTheTab(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$this->assertFalse(QuotationSetting::hasRegionComparison($this->eUserAdmin), 'le témoin : l\'administrateur du décor n\'a pas l\'onglet Régions');

		CommunityLib::updateSettings($this->eStructureNetwork, ['quotationResponseMinimum' => '1', 'quotationMinimum' => '5', 'quotationRegion' => 'RHA'], TRUE);

		$this->assertEquals([5, 'RHA'], $this->getSettings(), 'le témoin : le réseau a une région');

		$this->assertEquals(\ReloadAction::class, $this->callUpdate(['quotationResponseMinimum' => '1', 'quotationMinimum' => '6']), 'l\'administrateur enregistre ses réglages');
		$this->assertEquals([6, 'RHA'], $this->getSettings(), 'le réglage est écrit, la région reste');

		$this->assertEquals(\ReloadAction::class, $this->callUpdate(['quotationResponseMinimum' => '1', 'quotationMinimum' => '7', 'quotationRegion' => 'BRE']), 'une région postée à la main n\'empêche pas l\'enregistrement');
		$this->assertEquals([7, 'RHA'], $this->getSettings(), 'mais n\'est pas écrite');

		$this->callUpdate(['quotationResponseMinimum' => '1', 'quotationMinimum' => '8', 'quotationRegion' => '']);

		$this->assertEquals([8, 'RHA'], $this->getSettings(), 'pas même pour la retirer');

	}

	public function testRegionWithTheTab(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		foreach(['RHA' => 'RHA', 'BRE' => 'BRE', '' => NULL] as $posted => $expected) {

			CommunityLib::updateSettings($this->eStructureNetwork, ['quotationResponseMinimum' => '1', 'quotationMinimum' => '5', 'quotationRegion' => $posted], TRUE);

			$this->assertEquals([5, $expected], $this->getSettings(), '« '.$posted.' » est enregistré');

		}

	}

	public function testRegionFieldFollowsTheTab(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$eCommunity = \structure\CommunityLib::getByStructure($this->eStructureNetwork);

		$getForm = fn(bool $regions): string => new CommunityUi()->getSettingsForm($this->eStructureNetwork, $eCommunity, $regions);

		$this->assertTrue(str_contains($getForm(TRUE), 'name="quotationRegion"'), 'le compte qui a l\'onglet règle la région');
		$this->assertFalse(str_contains($getForm(FALSE), 'quotationRegion'), 'celui qui ne l\'a pas ne la voit pas');
		$this->assertTrue(str_contains($getForm(FALSE), 'name="quotationMinimum"'), 'le témoin : il voit les autres réglages');

	}

	/** Le nombre de fermes requis et la région du réseau, relus en base. */
	private function getSettings(): array {

		$eCommunity = \structure\Community::model()
			->select(['quotationMinimum', 'quotationRegion'])
			->whereStructure($this->eStructureNetwork)
			->get();

		return [$eCommunity['quotationMinimum'], $eCommunity['quotationRegion']];

	}

	/**
	 * L'enregistrement des réglages par l'administrateur du décor, joué comme `HttpRoute` le résout.
	 * Rend la classe de l'action levée.
	 */
	private function callUpdate(array $input): string {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$input += ['id' => $this->eStructureNetwork['id']];

		\user\ConnectionLib::setOnline($this->eUserAdmin);
		$this->forgetMemoization();

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'POST');

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [[], $input, $input];

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, 'quotation/community:doUpdateSettings'), new \stdClass());
			return 'aucune action';
		} catch(\Action $action) {
			return get_class($action);
		} finally {
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
			\user\ConnectionLib::setOnline($this->eUserInitial);
			$this->forgetMemoization();
		}

	}

}
?>
