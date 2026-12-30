<?php
namespace amap;

/**
 * Un tarif gratuit parmi des payants ne demande pas de moyen de règlement.
 *
 * 1. le formulaire d'adhésion porte de quoi masquer le moyen dès que le tarif gratuit est coché, et garde
 *    le moyen pour un tarif payant ;
 * 2. une demande au tarif gratuit arrive au bureau sans moyen, même si le formulaire en a posté un, à la
 *    première demande comme à la correction d'une demande en attente ;
 * 3. une demande au tarif payant garde le sien.
 *
 * Lancement : dev/test package=amap file=MembershipPriceFree
 */
class MembershipPriceFreeTest extends MembershipDueFixtureTest {

	/** Point 1. */
	public function testTheFormTiesTheMethodToThePaidPrices(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Normal' => 15.0, 'Solidaire' => 0.0], [\payment\MethodLib::CHECK]);

		$html = $this->renderRoute('amap/'.$eStructure['id'].'/adherer');

		$this->assertEquals(1, preg_match_all('/<input[^>]*name="price"[^>]*data-amount="0"|<input[^>]*data-amount="0"[^>]*name="price"/', $html), 'le tarif gratuit ne se reconnaît pas à son montant');
		$this->assertTrue(str_contains($html, 'name="method"'), 'témoin : le formulaire ne demande aucun moyen');
		$this->assertEquals(1, preg_match('/<div[^>]*amap-membership-method[^>]*>.*name="method"/s', $html), 'le moyen de règlement ne suit pas le tarif coché');
		$this->assertEquals(1, preg_match('/<div class="amap-membership-when">.{0,200}Vous réglerez la cotisation/su', $html), 'le moment du règlement ne suit pas le tarif coché');
		$this->assertTrue(str_contains(file_get_contents(LIME_DIRECTORY.'/commercialisation/amap/static/css/membershipPrice.css'), 'form:has([name="price"][data-amount="0"]:checked) .amap-membership-when'), 'un tarif gratuit annonce encore un règlement');
		$this->assertTrue(str_contains(file_get_contents(LIME_DIRECTORY.'/commercialisation/amap/static/css/membershipPrice.css'), 'form:has([name="price"][data-amount="0"]:checked) .amap-membership-method'), 'aucune règle ne masque le moyen sous un tarif gratuit');

	}

	/** Points 2 et 3. */
	public function testAFreeRequestKeepsNoMethod(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Normal' => 15.0, 'Solidaire' => 0.0], [\payment\MethodLib::CHECK]);

		[$free, $paid] = [$this->priceId('Solidaire'), $this->priceId('Normal')];
		$method = (string)\payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK)['id'];

		$eMembershipRequestFree = $this->receive($eStructure, ['email' => 'zz.gratuit@example.org', 'price' => $free, 'method' => $method]);

		$this->assertEquals(0.0, $eMembershipRequestFree['amount'], 'témoin : la demande n\'est pas au tarif gratuit');
		$this->assertTrue($this->methodOf($eMembershipRequestFree)->empty(), 'une demande gratuite annonce un moyen de règlement au bureau');

		// Une demande en attente ne se corrige que sous le compte dont l'adresse est prouvée.
		$this->connect();

		$eMembershipRequestPaid = $this->receive($eStructure, ['email' => self::EMAIL_EMPLOYEE, 'price' => $paid, 'method' => $method]);

		$this->assertEquals($method, (string)($this->methodOf($eMembershipRequestPaid)['id'] ?? ''), 'une demande payante a perdu son moyen de règlement');

		// La même personne corrige sa demande en attente : elle passe du tarif payant au gratuit.
		$this->connect();
		$this->executePage($this->pathCreate(), $this->input(['email' => self::EMAIL_EMPLOYEE, 'price' => $free, 'method' => $method]));

		$this->assertEquals($eMembershipRequestPaid['id'], $this->lastRequest($eStructure)['id'], 'témoin : la correction a ouvert une seconde demande');
		$this->assertTrue($this->methodOf($eMembershipRequestPaid)->empty(), 'la demande corrigée au tarif gratuit garde le moyen de la première');

	}

	private function connect(): void {

		\user\ConnectionLib::setOnline($this->getUser($this->userEmployee));
		$this->forgetSeed();

	}

	private function priceId(string $name): string {
		return (string)$this->cMembershipPrice->find(fn(MembershipPrice $eMembershipPrice) => $eMembershipPrice['name'] === $name)->first()['id'];
	}

	private function methodOf(MembershipRequest $eMembershipRequest): \payment\Method {

		return MembershipRequest::model()
			->select(['method'])
			->whereId($eMembershipRequest)
			->get()['method'];

	}

}
