<?php
namespace asset;

class RevisionUi {

	public function create(\structure\Structure $eStructure, Asset $eAsset, Revision $eRevision = new Revision()): \Panel {

		$eFinancialYear = $eStructure['eFinancialYear'];
		$netValue = $eAsset['netValueAtStart'] ?? 0.0;
		$amortizableBase = $eAsset['amortizableBaseAtStart'] ?? 0.0;

		// Le test d'existence se fige avant de poser la fiche sur l'élément : un Element devient
		// « non vide » dès qu'il porte une clé, et l'avertissement de remplacement s'afficherait
		// pour une révision qui n'existe pas — en lisant des durées absentes.
		$hasRevision = $eRevision->notEmpty();
		$hasOwnFiscalDuration = ($eAsset->hasFiscalDuration() and $eAsset['isFiscalKept']);
		$eRevision['asset'] = $eAsset;

		$form = new \util\FormUi();

		$h = '<div class="util-block">';

			$dialogOpen = $form->openAjax(
				\structure\StructureUi::urlConnected('/asset/revision:doCreate', $eStructure),
				['id' => 'panel-asset-revise', 'class' => 'panel-dialog']
			);

				$h .= $form->hidden('structure', $eStructure['id']);
				$h .= $form->hidden('asset', $eAsset['id']);

				$h .= $form->asteriskInfo();

				$h .= '<div class="util-block-info">';
					$h .= '<p>';
						$h .= s("La nouvelle durée prendra effet le {date}, premier jour de l'exercice. Les exercices précédents ne changent pas.", ['date' => \util\DateUi::numeric($eFinancialYear['startDate'])]);
					$h .= '</p>';
				$h .= '</div>';

				$h .= $form->group(
					s("Valeur nette comptable au {date}", ['date' => \util\DateUi::numeric($eFinancialYear['startDate'])]),
					'<b>'.\util\TextUi::money($netValue).'</b>'
				);

				// La valeur résiduelle reste au bilan sans être amortie : la base qui repart s'en distingue.
				if((float)$eAsset['residualValue'] > 0) {
					$h .= $form->group(
						s("Reste à amortir"),
						'<b>'.\util\TextUi::money($amortizableBase).'</b>'
					);
				}

				if($hasRevision) {

					$h .= '<div class="util-block-warning">';
						$h .= '<p>';
							$h .= $hasOwnFiscalDuration
								? s("La durée économique a déjà été modifiée pour cet exercice, de {old} à {new} mois.", ['old' => $eRevision['durationOld'], 'new' => $eRevision['durationNew']])
								: s("La durée a déjà été modifiée pour cet exercice, de {old} à {new} mois.", ['old' => $eRevision['durationOld'], 'new' => $eRevision['durationNew']]);
							$h .= ' '.s("La durée que vous allez indiquer remplacera celle de {value} mois.", $eRevision['durationNew']);
							$h .= ' '.s("Pour revenir à la durée précédente, indiquez {value} mois.", $eRevision['durationOld']);
						$h .= '</p>';
					$h .= '</div>';

				}

				$h .= $form->group(
					$hasOwnFiscalDuration ? s("Durée économique actuelle") : s("Durée actuelle"),
					'<b>'.s("{value} mois", $eAsset['economicDuration']).'</b>'
					.($hasOwnFiscalDuration ? \util\FormUi::info(s("Cette durée est celle de la comptabilité.")) : '')
					.(($hasOwnFiscalDuration === FALSE and $eAsset->hasFiscalDuration()) ? \util\FormUi::info(s("La nouvelle durée remplacera aussi la durée fiscale, actuellement de {value} mois.", $eAsset['fiscalDuration'])) : '')
				);

				if($hasOwnFiscalDuration) {
					$h .= $form->group(
						s("Durée fiscale"),
						'<b>'.s("{value} mois", $eAsset['fiscalDuration']).'</b>'.\util\FormUi::info(s("Cette durée ne sera pas modifiée."))
					);
				}

				// Le champ part de la durée courante : on modifie une durée, on n'en saisit pas une
				// depuis rien. L'annotation dépend de la fiche, donc elle se pose ici et non dans le
				// describer, qui ne connaît que la révision.
				$eRevision['durationNew'] = $eAsset['economicDuration'];

				$h .= $form->dynamicGroups($eRevision, ['durationNew*', 'reason'], [
					'durationNew*' => function($d) use($hasOwnFiscalDuration) {

						if($hasOwnFiscalDuration) {
							$d->label = s("Nouvelle durée économique totale");
						}

					},
				]);

				$h .= $form->group(
					'',
					$form->submit(s("Modifier la durée"))
				);

			$h .= $form->close();

		$h .= '</div>';

		return new \Panel(
			id         : 'panel-asset-revise',
			title      : s("Durée d'amortissement · <b>{value}</b>", encode($eAsset['description'])),
			dialogOpen : $dialogOpen,
			dialogClose: $form->close(),
			body       : $h,
		);

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Revision::model()->describer($property, [
			'date' => s("Date de la révision"),
			'type' => s("Nature"),
			'amortizableBase' => s("Nouvelle base amortissable"),
			'durationOld' => s("Durée précédente"),
			'fiscalDurationOld' => s("Durée fiscale précédente"),
			'durationNew' => s("Nouvelle durée totale"),
			'reason' => s("Motif"),
		]);

		switch($property) {

			case 'type' :
				$d->values = [
					Revision::DURATION => s("Durée d'amortissement"),
					Revision::VALUE => s("Valeur de l'immobilisation"),
					Revision::RESIDUAL_VALUE => s("Valeur résiduelle"),
					Revision::DEPRECIATION => s("Dépréciation"),
				];
				break;

			case 'durationNew':
				$d->attributes += ['min' => 1, 'max' => AssetSetting::AMORTIZATION_DURATION_MAX, 'step' => 1];
				$d->after = fn(\util\FormUi $form, Revision $e) => \util\FormUi::info(s("Comptée depuis la mise en service, le {date}.", ['date' => \util\DateUi::numeric($e['asset']['startDate'])]));
				$d->unit = s("mois");
				break;

			case 'reason':
				$d->field = 'textarea';
				$d->attributes = ['data-limit' => Revision::model()->getPropertyRange('reason')[1]];
				$d->after = \util\FormUi::info(s("Par exemple, un usage plus ou moins intensif que prévu."));
				break;

		}

		return $d;

	}

}
?>
