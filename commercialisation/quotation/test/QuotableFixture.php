<?php
namespace quotation;

/**
 * Une structure du décor à qui les pages de `suggestion.p.php` se servent (`Structure::acceptQuotation()`) : elle a une
 * existence juridique et un atelier coté.
 *
 * Un trait, hors d'un `.t.php` que le lanceur instancierait : chaque test qui en fait `use` le charge d'abord par
 * `require_once`, et appelle `forgetProductions()` une fois sa transaction défaite.
 */
trait QuotableFixture {

	/**
	 * Le décor ne pose ni l'existence juridique ni l'atelier, et la copie de production qu'est la base de dev les porte ou
	 * non : le test les pose dans la transaction quand ils manquent, comme le banc d'attaque du paquet
	 * (`AttackBenchTest::setUpQuotable()`).
	 */
	protected function setUpQuotable(int $structure): void {

		// Relue à chaque méthode : l'élément gardé par le test porterait encore l'existence juridique posée par la précédente, que sa transaction a défaite
		$eStructure = \structure\StructureLib::getById($structure);

		if($eStructure->isLegal() === FALSE) {
			\structure\StructureLib::updateLegal($eStructure);
		}

		$this->forgetProductions($eStructure);

		if($eStructure->acceptQuotation() === FALSE) {

			$fw = new \FailWatch();

			$eProduction = new \structure\Production(['structure' => $eStructure]);
			$eProduction->build(\structure\ProductionLib::getPropertiesCreate(), ['fqn' => 'maraichage', 'organic' => \structure\Production::NO], new \PropertyList('create'));

			$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('atelier de « '.$eStructure['name'].' » refusé : '.json_encode($fw->get())));

			\structure\ProductionLib::create($eProduction);

			$this->forgetProductions($eStructure);

		}

		$this->assertTrue(\structure\StructureLib::getById($structure)->acceptQuotation(), $eStructure['name'].' cote');

	}

	/** Les ateliers que `Structure::productions()` garde pour tout le processus, et le cache de 24 h qui les sert. */
	protected function forgetProductions(\structure\Structure $eStructure): void {

		new \ReflectionProperty(\structure\Structure::class, 'cProduction')->setValue(NULL, []);

		\structure\ProductionLib::deleteCache($eStructure);

	}

}
?>
