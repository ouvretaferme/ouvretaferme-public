<?php
namespace structure;

/**
 * Les écrans des sous-groupes : la page qui tient la liste, et le panneau qui en compose un.
 *
 * ⚠️ Ni le fichier ni la classe ne portent le suffixe `Ai`, pour la raison même qui en exempte les
 * éléments : le nom est imposé par le cadriciel. `FormUi::dynamicField()` résout le describer en
 * `$e->getModule().'Ui'` (`framework/util/ui/Form.u.php:415`), donc un `SectionUi` ne serait
 * jamais trouvé et les champs se rendraient sans libellé ni contrôle, sans la moindre erreur.
 *
 * Rien n'est calculé ici : les effectifs et les listes arrivent posés sur les éléments par
 * `page/section.p.php`, sous `cUser` pour les personnes rangées dans le sous-groupe et
 * `cMemberStructure` pour les adhésions du groupe entier, dont la composition tire ses libellés,
 * `ccStructure` pour les fermes de chacune.
 */
class SectionUi {

	public function __construct() {
		\Asset::css('structure', 'section.css');
	}

	/**
	 * La liste et la création, sur la page de gestion.
	 *
	 * ⚠️ Ce tableau et celui du tableau de bord portent les mêmes sous-groupes et ne doivent pas
	 * se ressembler : là-bas on lit et on compare, donc trois colonnes de chiffres et aucun geste ;
	 * ici on agit, donc les gestes et pas de colonne « fermes », qui ne sert aucune décision qu'on
	 * prend sur cet écran.
	 *
	 * ⚠️ La création vit sur la ligne de titre, comme partout ailleurs dans le produit. Elle ne
	 * reste ici que sur une liste vide, dans le bloc qui annonce l'absence : c'est alors le seul
	 * geste de l'écran, et l'envoyer chercher un bouton au-dessus du vide serait un détour.
	 */
	public function getManage(Structure $eStructure, \Collection $cSection, \Collection $cSectionClosed, Role $eRole = new Role()): string {

		if($cSection->notEmpty() or $cSectionClosed->notEmpty()) {
			return $this->getList($eStructure, $cSection, $cSectionClosed, $eRole);
		}

		$h = '<div class="util-block util-block-empty">';
			$h .= '<p>'.StructureUi::getText($eStructure, 'sectionEmpty').'</p>';

			// Une colonne : la création est une ligne, pas un formulaire à libellés. Le défaut du
			// cadriciel est `columns => 2`, qui pose form-columns et casserait la ligne.
			$form = new \util\FormUi(['columns' => 1]);

			$h .= $form->openAjax('/structure/section:doCreate');

				$h .= $form->hidden('structure', $eStructure);

				$h .= '<div class="section-create">';
					$h .= $form->dynamicField(
						new Section(),
						'name',
						fn(\PropertyDescriber $d) => $d->placeholder = StructureUi::getText($eStructure, 'sectionNew')
					);
					$h .= $form->submit(s("Créer"));
				$h .= '</div>';

			$h .= $form->close();

		$h .= '</div>';

		return $h;

	}

	/**
	 * Le panneau de création, ouvert par le bouton de la ligne de titre.
	 */
	public function create(Structure $eStructure, Section $eSection): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/structure/section:doCreate');

			$h .= $form->hidden('structure', $eStructure);
			$h .= $form->dynamicGroups($eSection, ['name*']);

			$h .= $form->group(
				content: $form->submit(s("Créer"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-section-create',
			title: StructureUi::getText($eStructure, 'sectionCreate'),
			body: $h
		);

	}

	/**
	 * Les clos ferment la liste, dans leur propre `tbody` : c'est ce qui pose le filet qui les
	 * sépare, sans une ligne de CSS. Ils restent atteignables, clore ne fermant rien.
	 */
	protected function getList(Structure $eStructure, \Collection $cSection, \Collection $cSectionClosed, Role $eRole): string {

		$h = '<table class="util-table-stack util-list-cards util-list-cards-subject-md-up section-list">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th>'.s("Nom").'</th>';
					$h .= '<th class="text-center">'.s("Membres").'</th>';
					$h .= '<th class="td-min-content"></th>';
				$h .= '</tr>';
			$h .= '</thead>';

			foreach([$cSection, $cSectionClosed] as $cSectionPart) {

				if($cSectionPart->empty()) {
					continue;
				}

				$h .= '<tbody>';

					foreach($cSectionPart as $eSection) {
						$h .= $this->getLine($eStructure, $eSection, $eRole);
					}

				$h .= '</tbody>';

			}

		$h .= '</table>';

		return $h;

	}

	/**
	 * Un sous-groupe n'a pas de fiche : au téléphone, le rang entier ouvre le menu de sa roue, où entrent aussi les
	 * deux gestes que le bureau garde sur le rang, renommer par le nom et inviter par le bouton.
	 */
	protected function getLine(Structure $eStructure, Section $eSection, Role $eRole): string {

		$members = $eSection['cUser']->count();

		// L'invitation entre directement dans ce sous-groupe, avec le rôle qu'il borne.
		$role = $eRole->notEmpty() ? '&memberRole='.$eRole['id'] : '';

		$urlUpdate = '/structure/section:update?id='.$eSection['id'];
		$urlInvite = '/structure/invite:createMember?structure='.$eStructure['id'].$role.$eSection->getInviteArgument();
		$urlCompose = '/structure/section:compose?id='.$eSection['id'];

		$invite = StructureUi::getText($eStructure, 'membersInvite');

		// Clore n'empêche que d'inviter : l'invitation partirait sans ce sous-groupe, et la personne n'y serait pas rangée.
		$withInvite = ($eSection->isClosed() === FALSE);

		$h = '<tr class="util-table-row-open'.($eSection->isClosed() ? ' color-muted' : '').'">';

			$h .= '<td class="util-list-subject section-line-name">';
				$h .= '<a href="'.$urlUpdate.'" class="util-table-row-name">'.encode($eSection['name']).'</a>';
				if($eSection->isClosed()) {
					$h .= ' '.StructureCommunityUi::getSectionClosed();
				}
			$h .= '</td>';

			$h .= '<td class="text-center util-table-stack-action util-table-stack-action-text">';
				$h .= '<div class="util-table-stack-table-only">'.\main\DesignUi::getCounter($members).'</div>';
				$h .= '<div class="util-table-stack-card-only">'.p("{value} membre", "{value} membres", $members).'</div>';
			$h .= '</td>';

			$h .= \main\DesignUi::getListSwipe(
				\main\DesignUi::getListSwipeAction('people-fill', s("Composer"), 'secondary', 'href="'.$urlCompose.'"').
				($withInvite ? \main\DesignUi::getListSwipeAction('person-plus-fill', s("Inviter"), 'secondary', 'href="'.$urlInvite.'"') : '')
			);

			$h .= '<td class="td-min-content util-table-stack-action">';
				$h .= '<div class="section-line-actions">';

					// ⚠️ Le mot du type et jamais « promotion » écrit en dur : ce fichier sert
					// chaque type de groupe, et un réseau d'accompagnement se voyait proposer de
					// clôturer une promotion qu'il n'a pas.
					$the = StructureUi::getText($eStructure, 'sectionThe');

					// Inviter passe devant composer : une promotion se peuple d'abord de gens qui
					// n'ont pas encore de compte, et composer ne range que ceux qui sont déjà là.
					if($withInvite) {
						$h .= '<div class="util-table-stack-table-only"><a href="'.$urlInvite.'" class="btn btn-outline-primary">'.$invite.'</a></div>';
					}

					$h .= '<div>';

						$items = '<a href="'.$urlUpdate.'" class="dropdown-item hide-md-up">'.s("Renommer {value}", $the).'</a>'; // le CSS ne fait pas du nom du rang une entrée de sa roue
						if($withInvite) {
							$items .= '<a href="'.$urlInvite.'" class="dropdown-item hide-md-up">'.$invite.'</a>'; // ni d'un bouton du rang
						}
						$items .= '<a href="'.$urlCompose.'" class="dropdown-item">'.s("Composer {value}", $the).'</a>';

						$items .= '<a data-ajax="/structure/section:doUpdateStatus" post-id="'.$eSection['id'].'" post-status="'.($eSection->isClosed() ? Section::OPEN : Section::CLOSED).'" class="dropdown-item">';
							$items .= $eSection->isClosed() ? s("Rouvrir {value}", $the) : s("Clôturer {value}", $the);
						$items .= '</a>';

						$items .= '<div class="dropdown-divider"></div>';

						// La confirmation nomme l'effectif parce que c'est exactement ce qu'on
						// perd : les membres restent membres, mais plus rien ne dit où ils
						// étaient rangés, et aucune contrainte de la base ne l'aurait signalé.
						// Un sous-groupe vide ne perd personne, et l'annoncer serait faux.
						$confirm = ($members > 0)
							? StructureUi::getText($eStructure, 'sectionDeleteWarning', $members)
							: s("Supprimer {value} ?", StructureUi::getText($eStructure, 'sectionThis'));

						$items .= '<a data-ajax="/structure/section:doDelete" post-id="'.$eSection['id'].'" class="dropdown-item" data-confirm="'.$confirm.'">';
							$items .= s("Supprimer {value}", $the);
						$items .= '</a>';

						$h .= \main\DesignUi::getGear($items, encode($eSection['name']), rowMenu: TRUE);

					$h .= '</div>';

				$h .= '</div>';
			$h .= '</td>';

		$h .= '</tr>';

		return $h;

	}

	public function update(Structure $eStructure, Section $eSection): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/structure/section:doUpdate');

			$h .= $form->hidden('id', $eSection['id']);
			$h .= $form->dynamicGroups($eSection, ['name*']);

			$h .= $form->group(
				content: $form->submit(s("Enregistrer"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-section-update',
			title: s("Renommer"),
			subTitle: StructureUi::getText($eStructure, 'section'),
			body: $h
		);

	}

	/**
	 * Composer se fait depuis le sous-groupe et jamais depuis la personne : y ranger dix-sept
	 * membres un par un demanderait dix-sept panneaux et dix-sept enregistrements, sans jamais
	 * montrer la promotion qu'on est en train de constituer.
	 *
	 * Le bouton vit dans le pied du panneau, qui est collant (`lime.css:181`), et il est relié au
	 * formulaire par l'attribut HTML `form` : le corps et le pied d'un `\Panel` sont deux nœuds
	 * distincts, aucune balise ne peut les envelopper tous les deux.
	 */
	public function compose(Structure $eStructure, Section $eSection): \Panel {

		$form = new \util\FormUi(['columns' => 1]);

		$h = $form->openAjax('/structure/section:doCompose', ['id' => 'section-compose']);

			$h .= $form->hidden('id', $eSection['id']);
			$h .= $form->dynamicField($eSection, 'users');

		$h .= $form->close();

		$footer = $form->submit(s("Enregistrer"), ['form' => 'section-compose']);

		return new \Panel(
			id: 'panel-section-compose',
			title: encode($eSection['name']),
			subTitle: StructureUi::getText($eStructure, 'section'),
			body: $h,
			footer: $footer
		);

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Section::model()->describer($property, [
			'name' => s("Nom"),
			'users' => s("Membres"),
			'status' => s("Statut")
		]);

		switch($property) {

			case 'users' :

				$d->field = fn(\util\FormUi $form, Section $e) => $form->checkboxes(
					'users[]',
					// SectionUi:: et non self:: : Closure::call() rebinde la portée du callback
					// sur PropertyDescriber (Form.u.php:522), où self ne désigne plus cette classe.
					SectionUi::getUserValues($e['cMemberStructure'], $e['ccStructure']),
					$e['cUser'],
					['columns' => 1]
				);

				break;

			case 'status' :

				$d->values = [
					Section::OPEN => s("Ouvert"),
					Section::CLOSED => s("Clos")
				];

				break;

		}

		return $d;

	}

	/**
	 * Les cases de la composition, indexées par id d'utilisateur : c'est ce que la colonne range.
	 * Les libellés viennent des adhésions, qui seules portent le rôle dans ce groupe. `$ccStructure` porte les fermes
	 * rattachées au groupe, indexées par compte : c'est par sa ferme qu'une personne se reconnait.
	 */
	public static function getUserValues(\Collection $cMember, \Collection $ccStructure): array {

		$values = [];

		foreach($cMember as $eMember) {

			$userId = $eMember['user']['id'];
			$cStructure = $ccStructure->offsetExists($userId) ? $ccStructure[$userId] : new \Collection();

			$h = '<div class="section-compose-member">';
				$h .= '<span>';
					$h .= encode($eMember['user']['firstName'].' '.$eMember['user']['lastName']);
					if($cStructure->notEmpty()) {
						$h .= ' <span class="util-annotation">'.encode(implode(', ', $cStructure->getColumn('name'))).'</span>';
					}
				$h .= '</span>';
				$h .= '<span class="color-muted">'.encode($eMember['role']['name']).'</span>';
			$h .= '</div>';

			$values[$userId] = $h;

		}

		return $values;

	}

}
?>
