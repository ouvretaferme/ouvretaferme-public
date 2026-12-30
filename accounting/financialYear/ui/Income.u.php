<?php
namespace financialYear;

/**
 * Le panneau de saisie des recettes d'une année civile que Ouvretaferme n'a pas (R17, planche du bout 6) :
 * une carte par catégorie, l'activité agricole d'abord, seule à porter les aides, et « Enregistrer » sous les
 * champs. Il s'ouvre depuis la carte de l'article 75, sur la page de l'exercice.
 */
class IncomeUi {

	/** @param bool $isFromCreation le panneau s'ouvre par-dessus la création d'un exercice, qu'il garde ouverte en se fermant */
	public static function url(int $year, bool $isFromCreation = FALSE): string {

		return \structure\StructureUi::urlConnected('/financialYear/income').'&year='.$year.($isFromCreation ? '&from=creation' : '');

	}

	/**
	 * @param string[] $categories les catégories proposées, dans l'ordre (`IncomeLib::getCategories()`)
	 * @param \Collection<string, Income> $cIncome les lignes de l'année, par catégorie
	 * @param bool $isTurnover l'année est lue en chiffre d'affaires, par le seuil d'une société à l'impôt sur les sociétés
	 * @param string|null $taxSystemCollected le régime sous lequel la carte agricole dit de saisir ce qui est payé (`IncomeLib::getTaxSystemCollected()`)
	 */
	public function update(\structure\Structure $eStructure, int $year, array $categories, \Collection $cIncome, bool $isTurnover, ?string $taxSystemCollected, bool $isFromCreation = FALSE): \Panel {

		$form = new \util\FormUi();

		$dialogOpen = $form->openAjax(
			\structure\StructureUi::urlConnected('/financialYear/income:doUpdate', $eStructure),
			['id' => 'panel-financial-year-income', 'class' => 'panel-dialog']
		);

		$h = $form->hidden('year', $year);

		if($isFromCreation) {
			$h .= $form->hidden('from', 'creation');
		}

		$agriculturalInfo = '';

		if($taxSystemCollected !== NULL and $isTurnover === FALSE) {

			$values = ['year' => $year, 'zero' => \util\TextUi::money(0.0, precision: 0)];

			$agriculturalInfo .= \main\DesignUi::getCallout('info',
				(($taxSystemCollected === FinancialYear::MICRO_BA) ?
					s("Saisissez les ventes et les aides payées en {year}, même si elles ont été facturées une autre année. Sans vente ni aide payée, saisissez {zero} HT et {zero} TTC.", $values) :
					s("Pour la limite du micro-BA, saisissez les ventes et les aides payées en {year}, même si elles ont été facturées une autre année. Sans vente ni aide payée, saisissez {zero} HT et {zero} TTC.", $values)).'<br/>'.
				s("Ne comptez ni les produits achetés puis revendus tels quels, ni les locations, ni les travaux agricoles faits chez d'autres. Ne comptez pas non plus les aides à l'investissement, les emprunts, les apports et les ventes de matériel.")
			);

		}

		$sections = [];

		foreach($categories as $category) {

			$eIncome = $cIncome->offsetExists($category) ? $cIncome[$category] : new Income(['incomeCategory' => $category]);

			$content = ($category === Income::AGRICULTURAL) ? $agriculturalInfo : '';

			foreach(Income::getPropertiesByCategory($category) as $property) {
				$content .= $isTurnover
					? $form->dynamicGroup($eIncome, $property.'['.$category.']', fn(\PropertyDescriber $d) => $d->label = self::getTurnoverLabel($property))
					: $form->dynamicGroup($eIncome, $property.'['.$category.']');
			}

			$sections[] = [
				'title' => \journal\IncomeBookUi::getCategoryName($category).(in_array($category, Income::ANCILLARY, TRUE) ? \account\AncillaryUi::getBetaStamp() : ''),
				'content' => $content,
			];

		}

		$h .= $form->cards($sections);

		$h .= $form->group(content: $form->submit(s("Enregistrer")));

		$title = $isTurnover ? s("Le chiffre d'affaires de {year}", ['year' => $year]) : s("Les recettes de {year}", ['year' => $year]);

		return new \Panel(
			id           : 'panel-financial-year-income',
			title        : $title,
			documentTitle: $title,
			subTitle     : s("Année civile, du 1er janvier au 31 décembre"),
			dialogOpen   : $dialogOpen,
			dialogClose  : $form->close(),
			body         : $h,
		);

	}

	private static function getTurnoverLabel(string $property): string {

		return match($property) {
			'amountExcludingVat' => s("Chiffre d'affaires HT"),
			'amountIncludingVat' => s("Chiffre d'affaires TTC"),
			'amountTaxableIncludingVat' => s("Dont chiffre d'affaires soumis à la TVA, TTC"),
			'amountSubsidy' => s("Aides et subventions comprises dans le chiffre d'affaires HT"),
		};

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Income::model()->describer($property, [
			'amountExcludingVat' => s("Recettes HT"),
			'amountIncludingVat' => s("Recettes TTC"),
			'amountTaxableIncludingVat' => s("Dont recettes soumises à la TVA, TTC"),
			'amountSubsidy' => s("Aides et subventions comprises dans les recettes HT"),
		]);

		switch($property) {

			case 'amountExcludingVat' :
			case 'amountIncludingVat' :
			case 'amountTaxableIncludingVat' :
			case 'amountSubsidy' :
				$d->type = 'float';
				$d->unit = s("€");
				break;

		}

		return $d;

	}

}
?>
