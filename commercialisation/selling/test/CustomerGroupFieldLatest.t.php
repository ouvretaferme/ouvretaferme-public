<?php
namespace selling;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Changer un client de catégorie refait son champ de groupes, dont le choix dépend d'elle. Ce champ est celui de la dernière
 * catégorie choisie, quel que soit l'ordre des réponses, et celui d'une fiche quittée ne se pose pas dans la suivante. Un
 * point de vente, qui ne se choisit qu'à la création, n'a pas de groupe et n'en reçoit pas.
 *
 * Sans base, et sur un formulaire réduit à la catégorie et à ce champ, lui-même réduit au type pour lequel il est rendu, que
 * l'enregistrement compare à la catégorie postée.
 *
 * Lancement : dev/test package=selling file=CustomerGroupFieldLatest
 */
class CustomerGroupFieldLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testFieldIsTheOneOfTheLastCategory(): void {

		$this->assertEquals([['pro', 'private'], 'private'], $this->play('
			click(getCategory("pro"));
			click(getCategory("private"));
			await answer(1, answers.private);
			await answer(0, answers.pro);
			return [requests.map(({body}) => body.get("type")), getFieldType()];
		'), 'les groupes des professionnels, arrivés après, ne se posent pas sur un client particulier');

	}

	public function testFieldStaysWithItsCustomer(): void {

		$this->assertEquals([1, 'private'], $this->play('
			click(getCategory("pro"));
			open(screens.customer);
			await answer(0, answers.pro);
			return [requests.length, getFieldType()];
		'), 'les groupes demandés pour une fiche quittée ne se posent pas dans celle ouverte depuis');

	}

	public function testFieldIsDroppedForAPointOfSale(): void {

		$this->assertEquals([1, ''], $this->play('
			open(screens.create);
			click(getCategory("pro"));
			click(getCategory("collective"));
			await answer(0, answers.pro);
			return [requests.length, getFieldType()];
		'), 'les groupes des professionnels, arrivés après, ne se posent pas sur un point de vente');

	}

	// Un enregistrement refusé pendant que le champ se refait pose son message sur l'ancien
	public function testRefusalFollowsTheField(): void {

		$this->assertEquals(['pro', 'Vérifiez les groupes'], $this->play('
			click(getCategory("pro"));
			get("#customer-group-field").append(...build(screens.refusal));
			await answer(0, answers.pro);
			return [getFieldType(), get("#customer-group-field .form-error-message").textContent];
		'), 'le refus reçu pendant la demande passe sur le champ qui remplace l\'ancien');

	}

	private function play(string $scenario): ?array {

		$form = new \util\FormUi();

		$getField = fn(?string $type): string => '<div id="customer-group-field">'.$form->hidden('groupsType', $type).'</div>';
		$getAnswer = fn(string $type): array => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('#customer-group-field')->outerHtml($getField($type)));

		$eCustomer = new Customer(['id' => PHP_INT_MAX, 'type' => Customer::PRIVATE, 'destination' => Customer::INDIVIDUAL]);

		$h = $form->openAjax('/selling/customer:doUpdate');
			$h .= $form->hidden('id', $eCustomer);
			$h .= $form->dynamicField($eCustomer, 'category');
			$h .= $getField(Customer::PRIVATE);
		$h .= $form->close();

		$create = $form->openAjax('/selling/customer:doCreate');
			$create .= $form->hidden('structure', PHP_INT_MAX);
			$create .= $form->dynamicField(new Customer(['type' => NULL, 'destination' => NULL]), 'category');
			$create .= $getField(NULL);
		$create .= $form->close();

		return $this->playScreen(
			['commercialisation/selling/static/js/customer.js'],
			['customer' => $h, 'create' => $create, 'refusal' => '<p class="form-error-message">Vérifiez les groupes</p>'],
			['private' => $getAnswer(Customer::PRIVATE), 'pro' => $getAnswer(Customer::PRO)],
			'
				const getCategory = category => get(`[name="category"][value="${category}"]`);
				const getFieldType = () => get(`[name="groupsType"]`).value;

				open(screens.customer);
			'.$scenario
		);

	}

}
?>
