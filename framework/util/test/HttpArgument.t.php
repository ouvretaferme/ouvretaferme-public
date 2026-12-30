<?php
namespace util;

/**
 * Un argument se pose dans une adresse et s'en retire de la même façon côté serveur (`HttpUi`) et dans le navigateur
 * (`lime.js`) : chaque cas se joue des deux côtés, sauf la valeur déjà préparée, que seul le serveur sait poser.
 *
 * Lancement : dev/test package=util file=HttpArgument
 */
class HttpArgumentTest extends \Test {

	/**
	 * Le navigateur n'envoie pas l'ancre au serveur : un argument écrit après elle est perdu au rechargement.
	 */
	public function testAnAnchorStaysAtTheEnd(): void {

		$this->assertSet([
			['/offres#offre-12', 'search', 'Vidal', '/offres?search=Vidal#offre-12'],
			['/offres?tab=offers#offre-12', 'search', 'Vidal', '/offres?tab=offers&search=Vidal#offre-12'],
			['/offres?search=Martin#offre-12', 'search', 'Vidal', '/offres?search=Vidal#offre-12'],
			['/offres#offre?search=Martin', 'search', 'Vidal', '/offres?search=Vidal#offre?search=Martin'],
		]);

		$this->assertRemoved([
			['/offres?search=Vidal#offre-12', 'search', '/offres#offre-12'],
			['/offres?tab=offers&search=Vidal#offre-12', 'search', '/offres?tab=offers#offre-12'],
			['/offres#offre?search=Vidal', 'search', '/offres#offre?search=Vidal'],
		]);

	}

	public function testANeighbourWhoseNameStartsTheSameIsKept(): void {

		$this->assertSet([
			['/plan?table=4', 'tab', 'sales', '/plan?table=4&tab=sales'],
			['/plan?table=4&tab=stock', 'tab', 'sales', '/plan?table=4&tab=sales'],
		]);

		$this->assertRemoved([
			['/plan?table=4', 'tab', '/plan?table=4'],
			['/plan?table=4&tab=sales', 'tab', '/plan?table=4'],
		]);

	}

	/**
	 * Une valeur porte des caractères que ni le navigateur ni le serveur n'encodent.
	 */
	public function testAValueLeavesWhole(): void {

		$values = ["l'ail", 'a_b', 'a.b', 'a+b', 'a~b', '(a)', '{page}', 'a=b', 'a/b', 'a@b', '%C3%A9', ''];

		$this->assertRemoved(array_map(fn(string $value) => ['/plan?search='.$value.'&page=2', 'search', '/plan?page=2'], $values));
		$this->assertSet(array_map(fn(string $value) => ['/plan?search='.$value.'&page=2', 'search', 'ail', '/plan?search=ail&page=2'], $values));

	}

	public function testAnArgumentWithoutValue(): void {

		$this->assertSet([
			['/plan', 'draft', NULL, '/plan?draft'],
			['/plan?draft=1&page=2', 'draft', NULL, '/plan?draft&page=2'],
			['/plan?draft&page=2', 'draft', 1, '/plan?draft=1&page=2'],
		]);

		$this->assertRemoved([
			['/plan?draft&page=2', 'draft', '/plan?page=2'],
			['/plan?page=2&draft', 'draft', '/plan?page=2'],
			['/plan?draft', 'draft', '/plan'],
		]);

	}

	/**
	 * Le serveur retient la dernière valeur d'un argument répété : la nouvelle est donc la seule qui reste.
	 */
	public function testARepeatedArgument(): void {

		$this->assertSet([
			['/plan?page=1&zone=3&page=2', 'page', 5, '/plan?page=5&zone=3'],
		]);

		$this->assertRemoved([
			['/plan?ids[]=1&zone=3&ids[]=2', 'ids[]', '/plan?zone=3'],
			['/plan?ids%5B%5D=1&zone=3', 'ids[]', '/plan?zone=3'],
		]);

	}

	public function testTheRestOfTheAddressDoesNotMove(): void {

		$this->assertSet([
			['https://www.exemple.test/plan', 'page', 2, 'https://www.exemple.test/plan?page=2'],
			['/plan', 'search', 'chou & navet', '/plan?search=chou%20%26%20navet'],
			['/plan', 'search', '$1', '/plan?search=%241'],
			['/plan/page/3?zone=3', 'page', 2, '/plan/page/3?zone=3&page=2'],
		]);

		// Zéro et la valeur vide se posent : « aucune comparaison », « tous les catalogues »
		$this->assertSet([
			['/plan?zone=3', 'compared', 0, '/plan?zone=3&compared=0'],
			['/plan?compared=12', 'compared', 0, '/plan?compared=0'],
			['/plan?catalog=12', 'catalog', '', '/plan?catalog='],
		]);

		$this->assertRemoved([
			['/plan?zone=3', 'page', '/plan?zone=3'],
			['/plan', 'page', '/plan'],
			['', 'page', ''],
		]);

	}

	/**
	 * Une valeur que l'appelant a déjà préparée, comme la place du numéro de page.
	 */
	public function testAPreparedValueIsNotEncoded(): void {

		$this->assertEquals('/plan?page={page}#liste', HttpUi::setArgument('/plan?page=3#liste', 'page', '{page}', FALSE));

	}

	/**
	 * @param array[] $cases Adresse, nom, valeur et adresse attendue
	 */
	private function assertSet(array $cases): void {

		$this->assertCases($cases, fn(array $case) => HttpUi::setArgument($case[0], $case[1], $case[2]), 'given => given[0].setArgument(given[1], given[2] === null ? undefined : given[2])');

	}

	/**
	 * @param array[] $cases Adresse, nom et adresse attendue
	 */
	private function assertRemoved(array $cases): void {

		$this->assertCases($cases, fn(array $case) => HttpUi::removeArgument($case[0], $case[1]), 'given => given[0].removeArgument(given[1])');

	}

	private function assertCases(array $cases, \Closure $server, string $browser): void {

		$expected = array_map(fn(array $case) => $case[count($case) - 1], $cases);

		$this->assertEquals($expected, array_map($server, $cases), 'côté serveur');
		$this->assertEquals($expected, $this->playBrowser($cases, $browser), 'dans le navigateur');

	}

	private function playBrowser(array $cases, string $change): ?array {

		return $this->evalNode('
			const source = require("fs").readFileSync('.json_encode(__DIR__.'/../static/js/lime.js').', "utf8");

			for(const name of ["replaceArgument", "removeArgument", "setArgument"]) {

				const start = source.indexOf("String.prototype."+ name +" = ");

				if(start !== -1) {
					eval(source.substring(start, source.indexOf("\n};", start) + 3));
				}

			}

			console.log(JSON.stringify('.json_encode($cases).'.map('.$change.').map(String)));
		');

	}

}
?>
