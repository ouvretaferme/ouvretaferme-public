<?php
namespace selling;

/** Ce que la structure lit des ventes dont la TVA est à corriger (`VatChangeLib`), sur l'écran TVA et sur la liste des ventes. */
class VatChangeUi {

	/**
	 * Un bloc par changement de redevabilité, avec le nombre de ventes de chaque type et le lien qui les montre. `$correction`
	 * est celle que la liste filtre déjà : le bloc donne alors la marche à suivre pour ces ventes. Le bouton qui cesse de les
	 * signaler n'est montré qu'à qui peut changer le réglage de la TVA : toute l'équipe lit la liste.
	 *
	 * @param array<string, array<string, mixed>> $toCorrect VatChangeLib::getToCorrect()
	 */
	public function getToCorrect(\structure\Structure $eStructure, array $toCorrect, ?string $correction = NULL): string {

		if($correction !== NULL) {

			[, $type, $since] = explode('-', $correction, 3);

			return isset($toCorrect[$since]['numbers'][$type]) ? $this->getSteps($eStructure, $toCorrect[$since], $type) : '';

		}

		$h = '';
		$canIgnore = $eStructure->conf()->assertUpdateVat();

		foreach($toCorrect as $change) {

			$number = $this->getNumber($change);

			$h .= '<div class="util-block-todo">';

				$h .= '<h4>'.$this->getChange($change).'</h4>';
				$h .= '<p>'.$this->getReason($change).'</p>';

				$h .= '<ul>';

					foreach(VatChangeLib::TYPES as $type) {

						if(isset($change['numbers'][$type])) {
							$h .= '<li>'.$this->getType($type, $change['numbers'][$type]['number']).' <a href="'.$this->getUrl($eStructure, $change, $type).'">'.p("Voir cette vente", "Voir ces ventes", $change['numbers'][$type]['number']).'</a></li>';
						}

					}

				$h .= '</ul>';

				if($canIgnore) {
					$confirm = p("Ne plus signaler cette vente ? Sa TVA ne change pas. Ce choix vaut pour tous les membres de votre structure, et vous ne pourrez pas l'annuler.", "Ne plus signaler ces ventes ? Leur TVA ne change pas. Ce choix vaut pour tous les membres de votre structure, et vous ne pourrez pas l'annuler.", $number);
					$h .= '<a data-ajax="/structure/configuration:doIgnoreVatSales" post-id="'.$eStructure['id'].'" post-date="'.$change['since'].'" post-direction="'.$change['direction'].'" post-number="'.$number.'" class="btn btn-outline-primary" data-confirm="'.$confirm.'">'.p("Ne plus signaler cette vente", "Ne plus signaler ces ventes", $number).'</a>';
				}

			$h .= '</div>';

		}

		return $h;

	}

	private function getNumber(array $change): int {
		return array_sum(array_column($change['numbers'], 'number'));
	}

	/** La liste des ventes d'un type que ce changement laisse à corriger. */
	private function getUrl(\structure\Structure $eStructure, array $change, string $type): string {
		return \structure\StructureUi::urlSellingSalesAll($eStructure).'?vat='.$change['direction'].'-'.$type.'-'.$change['since'];
	}

	/** Un régime dont le dernier jour est passé se dit au passé, avec ses deux dates. */
	private function isOver(array $change): bool {
		return ($change['until'] !== NULL and $change['until'] < \Clock::date());
	}

	private function getChange(array $change): string {

		$isExcess = ($change['direction'] === VatChangeLib::EXCESS);
		$since = \util\DateUi::numeric($change['since'], \util\DateUi::DATE);

		if($this->isOver($change)) {

			$dates = ['from' => $since, 'until' => \util\DateUi::numeric($change['until'], \util\DateUi::DATE)];

			return $isExcess ?
				s("Vous n'étiez pas redevable de la TVA du {from} au {until}", $dates) :
				s("Vous étiez redevable de la TVA du {from} au {until}", $dates);

		}

		// Rien ne dit que la situation était l'autre la veille : le plus ancien choix est souvent daté du début d'un exercice
		if($change['hasVatBefore'] === NULL) {
			return $isExcess ?
				s("Vous n'êtes pas redevable de la TVA") :
				s("Vous êtes redevable de la TVA");
		}

		return $isExcess ?
			s("Vous n'êtes plus redevable de la TVA depuis le {date}", ['date' => $since]) :
			s("Vous êtes redevable de la TVA depuis le {date}", ['date' => $since]);

	}

	/**
	 * Une vente est comptée quand elle a été enregistrée sous l'autre régime (`VatChangeLib::applyRegime()`), ce qui reste vrai
	 * quand la redevabilité d'avant est inconnue, et d'une vente créée après le changement.
	 */
	private function getReason(array $change): string {

		$isExcess = ($change['direction'] === VatChangeLib::EXCESS);
		$number = $this->getNumber($change);

		// Les ventes d'un changement ancien ne sont pas comptées depuis son début (`VatChangeLib::getFirstDate()`)
		$from = \util\DateUi::numeric($change['from'], \util\DateUi::DATE);

		if($this->isOver($change)) {

			if($change['from'] === $change['since']) {
				$h = $isExcess ?
					p("{value} vente de cette période a de la TVA en trop, parce qu'elle a été enregistrée comme si vous étiez redevable.", "{value} ventes de cette période ont de la TVA en trop, parce qu'elles ont été enregistrées comme si vous étiez redevable.", $number) :
					p("La TVA manque sur {value} vente de cette période, parce que cette vente a été enregistrée comme si vous n'étiez pas redevable.", "La TVA manque sur {value} ventes de cette période, parce que ces ventes ont été enregistrées comme si vous n'étiez pas redevable.", $number);
			} else {

				$dates = ['from' => $from, 'until' => \util\DateUi::numeric($change['until'], \util\DateUi::DATE)];

				$h = $isExcess ?
					p("{value} vente datée du {from} au {until} a de la TVA en trop, parce qu'elle a été enregistrée comme si vous étiez redevable.", "{value} ventes datées du {from} au {until} ont de la TVA en trop, parce qu'elles ont été enregistrées comme si vous étiez redevable.", $number, $dates) :
					p("La TVA manque sur {value} vente datée du {from} au {until}, parce que cette vente a été enregistrée comme si vous n'étiez pas redevable.", "La TVA manque sur {value} ventes datées du {from} au {until}, parce que ces ventes ont été enregistrées comme si vous n'étiez pas redevable.", $number, $dates);

			}

		} else {
			$h = $isExcess ?
				p("{value} vente datée du {date} ou après a de la TVA en trop, parce qu'elle a été enregistrée comme si vous étiez redevable.", "{value} ventes datées du {date} ou après ont de la TVA en trop, parce qu'elles ont été enregistrées comme si vous étiez redevable.", $number, ['date' => $from]) :
				p("La TVA manque sur {value} vente datée du {date} ou après, parce que cette vente a été enregistrée comme si vous n'étiez pas redevable.", "La TVA manque sur {value} ventes datées du {date} ou après, parce que ces ventes ont été enregistrées comme si vous n'étiez pas redevable.", $number, ['date' => $from]);
		}

		return $h.' '.p("Corrigez la TVA de cette vente pour être en accord avec votre situation à la date de la vente.", "Corrigez la TVA de ces ventes pour être en accord avec votre situation à la date de chaque vente.", $number);

	}

	private function getTitle(string $direction, int $number): string {

		return match($direction) {
			VatChangeLib::EXCESS => p("TVA en trop sur {value} vente", "TVA en trop sur {value} ventes", $number),
			VatChangeLib::MISSING => p("TVA manquante sur {value} vente", "TVA manquante sur {value} ventes", $number),
		};

	}

	private function getType(string $type, int $number): string {

		return match($type) {
			VatChangeLib::FREE => p("{value} vente sans facture", "{value} ventes sans facture", $number),
			VatChangeLib::INVOICED => p("{value} vente avec facture", "{value} ventes avec facture", $number),
			VatChangeLib::ACCOUNTED => p("{value} vente à corriger en comptabilité", "{value} ventes à corriger en comptabilité", $number),
		};

	}

	/** La marche à suivre pour les ventes de ce sens et de ce type : une phrase ne s'affiche que si elle vaut pour l'une d'elles. */
	private function getSteps(\structure\Structure $eStructure, array $change, string $type): string {

		$isExcess = ($change['direction'] === VatChangeLib::EXCESS);
		$numbers = $change['numbers'][$type];
		$number = $numbers['number'];
		$date = ['date' => \util\DateUi::numeric($change['since'], \util\DateUi::DATE)];

		if($type === VatChangeLib::ACCOUNTED) {

			$title = $this->getType($type, $number);

			$before = [$isExcess ?
				p("Corrigez la TVA en trop de cette vente par une écriture en comptabilité, pas sur la vente.", "Corrigez la TVA en trop de ces ventes par des écritures en comptabilité, pas sur les ventes.", $number) :
				p("Enregistrez la TVA manquante de cette vente en comptabilité, pas sur la vente, puis déclarez cette TVA.", "Enregistrez la TVA manquante de ces ventes en comptabilité, pas sur les ventes, puis déclarez cette TVA.", $number)
			];

		} else {

			$title = $this->getTitle($change['direction'], $number);

			if($this->isOver($change)) {
				$before = [$isExcess ?
					p("À la date de cette vente, vous n'étiez pas redevable de la TVA.", "À la date de ces ventes, vous n'étiez pas redevable de la TVA.", $number) :
					p("À la date de cette vente, vous étiez redevable de la TVA.", "À la date de ces ventes, vous étiez redevable de la TVA.", $number)
				];
			} else {
				$before = [$isExcess ?
					p("À la date de cette vente, vous n'êtes pas redevable de la TVA.", "À la date de ces ventes, vous n'êtes pas redevable de la TVA.", $number) :
					p("À la date de cette vente, vous êtes redevable de la TVA.", "À la date de ces ventes, vous êtes redevable de la TVA.", $number)
				];
			}

			// Avant la marche : une copie livrée n'a plus de prix modifiable
			if($numbers['excluding'] > 0) {
				$before[] = $isExcess ?
					s("Pour une vente en prix hors taxes, le total baisse du montant de la TVA. Si votre client a déjà payé cette TVA, remboursez-la ou convenez avec lui d'un nouveau prix.") :
					s("Pour une vente en prix hors taxes, en général à un professionnel, la TVA est ajoutée au total. Si vous voulez garder le même total, baissez les prix en dupliquant la vente.");
			}

		}

		if($numbers['paidBefore'] > 0) {
			$before[] = $isExcess ?
				s("Pour une vente réglée en partie avant le {date}, la TVA de ce que vous aviez déjà encaissé reste due.", $date) :
				s("Pour une vente réglée en partie avant le {date}, la TVA n'est pas due sur ce que vous aviez déjà encaissé.", $date);
		}

		if($numbers['paidBeforeUnknown'] > 0) {

			$paidBefore = s("Si vous êtes au régime simplifié de l'agriculture, la TVA n'est pas due sur ce que vous avez encaissé avant le {date}.", $date);

			if($numbers['settledBeforeUnknown'] > 0) {
				$paidBefore .= ' '.s("Dans ce cas, ne corrigez pas une vente réglée en entier avant cette date.");
			}

			$before[] = $paidBefore;

		}

		$steps = [];
		$after = [];

		switch($type) {

			case VatChangeLib::FREE :
				$steps = $isExcess ? $this->getRateSteps($numbers) : $this->getCopySteps($numbers);
				break;

			case VatChangeLib::INVOICED :

				if($numbers['proforma'] > 0) {
					// Tant qu'aucune vente n'est sans facture, la liste où mènerait le lien est vide
					$before[] = isset($change['numbers'][VatChangeLib::FREE]) ?
						s("Si la vente a un proforma, supprimez-le, puis corrigez la vente comme une <link>vente sans facture</link>.", ['link' => '<a href="'.$this->getUrl($eStructure, $change, VatChangeLib::FREE).'">']) :
						s("Si la vente a un proforma, supprimez-le. La vente sera ensuite signalée parmi les ventes sans facture.");
				}

				if($numbers['grouped'] > 0) {
					$before[] = s("Si la facture a plusieurs ventes, faites chaque étape pour toutes ses ventes. Facturez les copies ensemble, et les avoirs ensemble.");
				}

				// La copie prend le régime du jour (`SaleLib::fillVat()`)
				if($number > $numbers['proforma']) {
					$steps = $this->getInvoicedSteps($isExcess, (bool)$eStructure->conf()['hasVat'], $numbers);
				}

				break;

		}

		// Le taux d'une vente sans facture se change sans toucher au règlement
		if($steps !== [] and $numbers['reconciled'] > 0 and ($isExcess === FALSE or $type === VatChangeLib::INVOICED)) {
			$after[] = s("Si le rapprochement bancaire du règlement a été supprimé, refaites-le.");
		}

		if($isExcess and $numbers['invoicedPro'] > 0) {
			$after[] = s("Vous devez quand même la TVA écrite sur la facture d'un client professionnel, tant que vous ne lui avez pas envoyé de facture corrigée.");
		}

		if($type === VatChangeLib::INVOICED and $numbers['imported'] > 0) {
			$after[] = s("Si la vente est déjà intégrée en comptabilité, vérifiez ensuite la TVA des écritures de la vente, de l'avoir et de la nouvelle facture.");
		}

		// Deux gestes se lisent en une phrase
		if($steps !== [] and count($steps) < 3) {
			$before[] = implode(' ', $steps);
			$steps = [];
		}

		$getParagraphs = fn(array $texts) => implode('', array_map(fn(string $text) => '<p>'.$text.'</p>', $texts));

		$h = '<div class="util-block-todo">';
			$h .= '<h4>'.$title.'</h4>';
			$h .= $getParagraphs($before);
			$h .= ($steps === []) ? '' : '<ol><li>'.implode('</li><li>', $steps).'</li></ol>';
			$h .= $getParagraphs($after);
		$h .= '</div>';

		return $h;

	}

	private function getRateSteps(array $numbers): array {

		$rate = ($numbers['shipping'] > 0) ?
			s("Mettez à 0 % le taux de TVA de chaque article, et celui des frais de livraison avec <b>Modifier la vente</b>.") :
			s("Mettez à 0 % le taux de TVA de chaque article.");

		if($numbers['delivered'] === 0) {
			return [$rate];
		}

		return [
			s("Si la vente est livrée, remettez-la à l'état <b>Confirmé</b>."),
			$rate,
			s("Si la vente était livrée, repassez-la à l'état <b>Livré</b>."),
		];

	}

	private function getCopySteps(array $numbers): array {

		$steps = [s("Dupliquez la vente avec la même date et le même état. La copie aura de la TVA.")];

		if($numbers['paid'] > 0) {
			$steps[] = s("Si un règlement est noté sur la vente d'origine, supprimez-le avec <b>Changer le règlement</b> et notez-le sur la copie, avec le même mode, le même montant et la même date.");
		}

		if($numbers['draft'] === $numbers['number']) {
			$last = s("Supprimez la vente d'origine.");
		} else if($numbers['draft'] > 0) {
			$last = s("Annulez la vente d'origine, ou supprimez-la si elle est en brouillon.");
		} else {
			$last = s("Annulez la vente d'origine.");
		}

		// Un brouillon qui a déjà été confirmé ne se supprime plus (`Sale::acceptDelete()`)
		if($numbers['draftSecured'] > 0) {
			$last .= ' '.s("Si un brouillon ne peut pas être supprimé, passez-le à l'état <b>Confirmé</b>, puis annulez-le.");
		}

		$steps[] = $last;

		return $steps;

	}

	/**
	 * Une vente se facture une fois livrée (`SellingSetting::SALE_INVOICE_STATUS`), et les formulaires proposent un autre état.
	 * L'avoir vient en dernier : il sort la vente de la liste, et cette marche avec elle.
	 */
	private function getInvoicedSteps(bool $isExcess, bool $isCopyTaxed, array $numbers): array {

		if($isExcess and $isCopyTaxed) {

			// Le formulaire de copie ne montre pas le taux, qui ne se change plus sur une vente livrée
			$steps = [
				s("Dupliquez la vente à la même date, à l'état <b>Confirmé</b>."),
				($numbers['shipping'] > 0) ?
					s("Mettez à 0 % le taux de TVA de chaque article de la copie, et celui des frais de livraison avec <b>Modifier la vente</b>.") :
					s("Mettez à 0 % le taux de TVA de chaque article de la copie."),
				s("Passez la copie à l'état <b>Livré</b>, puis facturez-la."),
			];

		} else {

			$steps = [
				$isExcess ?
					s("Dupliquez la vente à la même date, à l'état <b>Livré</b>. La copie n'aura pas de TVA.") :
					s("Dupliquez la vente à la même date, à l'état <b>Livré</b>. La copie aura de la TVA."),
				s("Facturez la copie."),
			];

		}

		if($numbers['paid'] > 0) {
			$steps[] = s("Si un règlement est noté sur la première facture, supprimez-le et notez-le sur la nouvelle, avec le même mode, le même montant et la même date.");
		}

		$steps[] = s("Depuis la vente d'origine, créez un avoir à l'état <b>Livré</b>, facturez-le, puis envoyez l'avoir et la nouvelle facture à votre client.");

		return $steps;

	}

	/**
	 * Ce qu'un changement laissera à corriger, avant de l'enregistrer. `$from` est la date à partir de laquelle ses ventes sont
	 * comptées (`VatChangeLib::getFrom()`), plus tardive que la sienne pour un changement ancien.
	 */
	public function getAfter(int $number, bool $hasVat, string $from, string $effectiveAt): string {

		$date = ['date' => \util\DateUi::numeric($from, \util\DateUi::DATE)];

		$h = $hasVat ?
			p("La TVA manquera sur {value} vente datée du {date} ou après.", "La TVA manquera sur {value} ventes datées du {date} ou après.", $number, $date) :
			p("{value} vente datée du {date} ou après aura de la TVA en trop.", "{value} ventes datées du {date} ou après auront de la TVA en trop.", $number, $date);

		$h .= ' ';

		// Une copie faite avant la date garderait le régime d'avant
		$h .= ($effectiveAt > \Clock::date()) ?
			p("Vous devrez la corriger à partir de cette date.", "Vous devrez les corriger à partir de cette date.", $number) :
			p("Vous devrez la corriger après ce changement.", "Vous devrez les corriger après ce changement.", $number);

		return $h;

	}

}
?>
