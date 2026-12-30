<?php
namespace preaccounting;

/** Le numéro de compte d'une écriture, dans l'aperçu d'un mois : un lien, que son champ remplace au clic (PreaccountingImport). */
class ImportAccountUi {

	/**
	 * @param array $target Ce qui porte le compte de l'écriture (ImportAccountLib::prepare())
	 * @param $label Le numéro de compte et l'infobulle qui le nomme
	 */
	public function getEntry(\util\FormUi $form, \structure\Structure $eStructure, \Element $eElement, array $target, string $accountLabel, string $label): string {

		$property = match($target['type']) {
			'sale' => 'privateAccountNumber['.$target['key'].']',
			'purchase' => 'accountNumber['.$target['key'].']',
			'bank' => 'importAccountNumber['.$eElement['id'].']',
		};

		$field = match($target['type']) {
			'sale' => new SaleAccountUi()->getAccountAutocomplete($form, $eStructure, property: $property),
			'purchase' => new PurchaseUi()->getAccountInput($form, $eStructure, new \invoicing\Line(['account' => new \account\Account(), 'accountNumber' => NULL]), [], [], $property),
			'bank' => $form->dynamicField(new \bank\Cashflow(['id' => $eElement['id'], 'date' => $eElement['date'], 'eAccountImport' => new \account\Account()]), $property),
		};

		$attributes = [
			'class' => 'preaccounting-import-account',
			'data-account' => $target['key'],
			'data-name' => $property,
			'data-number' => $accountLabel,
		];

		if($target['type'] === 'bank') {
			$attributes['data-try'] = \structure\StructureUi::urlConnected('/preaccounting/bank:doTryAccount', $eStructure);
			$attributes['data-from'] = mb_substr($eElement['date'], 0, 7).'-01';
			$attributes['data-id'] = $eElement['id'];
		}

		$h = '<div '.attrs($attributes).'>';
			$h .= '<a onclick="PreaccountingImport.openAccount(this)" class="preaccounting-import-account-link">'.$label.'</a>';
			$h .= '<div class="preaccounting-import-account-field" data-wrapper="'.$property.'" hidden>'.$field.'</div>';
			if($target['type'] === 'bank') {

				$h .= '<div class="preaccounting-import-account-declined color-muted" hidden>'.s("Cette opération ne sera pas importée.").' <a onclick="PreaccountingImport.restoreAccount(this)">'.s("Annuler").'</a></div>';

				if($eElement->offsetExists('accountNumberChosen')) {
					$h .= $form->hidden($property, $eElement['accountNumberChosen'], ['data-account-chosen' => TRUE, 'onrender' => 'PreaccountingImport.renderAccount(this)']);
				}

			}

		$h .= '</div>';

		return $h;

	}

}
?>
