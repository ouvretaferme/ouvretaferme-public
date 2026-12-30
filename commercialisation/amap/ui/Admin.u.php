<?php
namespace amap;

class AdminUi {

	/**
	 * Une AMAP par rang, dans la forme de la liste des fermes (`\structure\AdminUi::displayStructures()`). Au
	 * téléphone, la carte ouvre la fiche de cette liste, qui montre les gérants.
	 */
	public function getList(\Collection $cStructure, \Search $search): string {

		if($cStructure->empty()) {
			return '<div class="util-empty">'.s("Il n'y a aucune AMAP à afficher.").'</div>';
		}

		$uiStructure = new \structure\AdminUi();

		$h = '<table class="util-table-stack util-table-stack-md-down util-table-stack-headed util-list-cards util-list-cards-subject-md-up admin-list">';
			$h .= '<thead class="thead-sticky">';
				$h .= '<tr>';
					$h .= '<th class="text-center util-table-stack-table-only">'.$search->linkSort('id', '#', SORT_DESC).'</th>';
					$h .= '<th class="util-table-stack-table-only"></th>';
					$h .= '<th class="util-table-stack-headed-subject">';
						$h .= $search->linkSort('name', s("Nom"));
						// Au téléphone, le numéro et les deux nombres sont sous le nom et n'ont pas de colonne : leur tri suit celui du nom
						$h .= '<span class="util-table-stack-card-only"> / '.$search->linkSort('id', '#', SORT_DESC).' / '.$search->linkSort('producers', s("Producteurs"), SORT_DESC).' / '.$search->linkSort('customers', s("Adhérents"), SORT_DESC).'</span>';
					$h .= '</th>';
					$h .= '<th class="util-table-stack-table-only">'.s("Ville").'</th>';
					$h .= '<th class="util-table-stack-table-only">'.s("Gérants").'</th>';
					$h .= '<th class="text-end util-table-stack-table-only">'.$search->linkSort('producers', s("Producteurs"), SORT_DESC).'</th>';
					$h .= '<th class="text-end util-table-stack-table-only">'.$search->linkSort('customers', s("Adhérents"), SORT_DESC).'</th>';
					$h .= '<th class="text-end">'.$search->linkSort('createdAt', s("Création"), SORT_DESC).'</th>';
					$h .= '<th></th>';
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= '<tbody>';

			foreach($cStructure as $eStructure) {

				$city = $uiStructure->getCity($eStructure);
				$producers = p("{value} producteur", "{value} producteurs", $eStructure['producers']);
				$customers = p("{value} adhérent", "{value} adhérents", $eStructure['customers']);

				$h .= '<tr class="util-table-row-open'.($eStructure['status'] === \structure\Structure::CLOSED ? ' tr-muted tr-struck' : '').'">';
					$h .= '<td class="text-center util-table-stack-table-only">'.$eStructure['id'].'</td>';
					$h .= '<td class="structure-admin-vignette util-table-stack-table-only">'.$uiStructure->getLogo($eStructure).'</td>';
					$h .= '<td class="util-list-subject">';
						$h .= '<a href="'.\structure\StructureUi::url($eStructure).'" class="util-table-row-name">'.encode($eStructure['name']).'</a>';
					$h .= '</td>';
					$h .= '<td class="util-table-stack-table-only">'.$city.'</td>';
					$h .= '<td class="td-vertical-align-top util-table-stack-table-only">'.$this->getManagers($eStructure['cMember']).'</td>';
					$h .= '<td class="text-end util-table-stack-table-only">'.\util\TextUi::number($eStructure['producers']).'</td>';
					$h .= '<td class="text-end util-table-stack-table-only">'.\util\TextUi::number($eStructure['customers']).'</td>';
					$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">'.\util\DateUi::numeric($eStructure['createdAt'], \util\DateUi::DATE).'</td>';
					$h .= '<td class="util-table-stack-block util-table-stack-card-only">';
						$h .= '<div class="util-annotation util-text-ellipsis">'.s("#{value}", $eStructure['id']).($city === '' ? '' : ' · '.$city).'</div>';
						$h .= '<div class="util-annotation">'.$producers.' · '.$customers.'</div>';
					$h .= '</td>';
					$h .= '<td class="util-table-stack-action">';
						$h .= '<a href="/structure/admin/:get?id='.$eStructure['id'].'" class="util-table-stack-card-only">'.\Asset::icon('chevron-right').'</a>';
					$h .= '</td>';
				$h .= '</tr>';

			}

			$h .= '</tbody>';
		$h .= '</table>';

		return \main\AdminUi::getBlock($h);

	}

	protected function getManagers(\Collection $cMember): string {

		if($cMember->empty()) {
			return '-';
		}

		return '<small>'.implode('<br/>', $cMember->makeArray(fn(\structure\Member $eMember) => '<a href="'.\user\AdminUi::urlUser($eMember['user']).'">'.$eMember['user']->getName().'</a>')).'</small>';

	}

}
?>
