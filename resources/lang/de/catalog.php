<?php

declare(strict_types=1);

/*
 * German texts of deleting and archiving catalog entries (Admin → Products
 * → Delete, bulk deletion, deleting games). Keys with "|" hold the forms
 * singular|plural (Translator::plural()).
 */
return [
    // Product list: tabs, filter, actions
    'Archived' => 'Archiviert',
    'Inactive' => 'Inaktiv',
    'Restore' => 'Wiederherstellen',
    'Delete :name' => ':name löschen',
    'No archived products.' => 'Keine archivierten Produkte.',
    'Archived products were in use when they were deleted. They cannot be ordered; services, orders and invoices keep them. Restore one to sell it again.' => 'Archivierte Produkte waren beim Löschen in Verwendung. Sie können nicht mehr bestellt werden; Dienste, Bestellungen und Rechnungen behalten sie. Stellen Sie ein Produkt wieder her, um es erneut zu verkaufen.',

    // Product form
    'Delete product' => 'Produkt löschen',
    'Archive product' => 'Produkt archivieren',
    'Delete or archive…' => 'Löschen oder archivieren …',
    'A product that was never ordered is deleted permanently. A product in use (services, orders, package changes) is archived instead: it can no longer be ordered, but contracts, invoices and renewals keep working.' => 'Ein Produkt, das nie bestellt wurde, wird endgültig gelöscht. Ein Produkt in Verwendung (Dienste, Bestellungen, Paketwechsel) wird stattdessen archiviert: Es kann nicht mehr bestellt werden, Verträge, Rechnungen und Verlängerungen laufen aber weiter.',
    'Archived since :date: this product is in use, so it was archived instead of deleted. It cannot be ordered; existing services keep running and renewing. It stays inactive until it is restored.' => 'Archiviert seit :date: Dieses Produkt ist in Verwendung und wurde deshalb archiviert statt gelöscht. Es kann nicht bestellt werden; bestehende Dienste laufen weiter und verlängern sich. Es bleibt inaktiv, bis es wiederhergestellt wird.',
    'Archived products stay inactive until they are restored.' => 'Archivierte Produkte bleiben inaktiv, bis sie wiederhergestellt werden.',

    // Confirmation page of one product
    'Back to the product' => 'Zurück zum Produkt',
    'Back to the archive' => 'Zurück zum Archiv',
    'This product is archived already (since :date). It stays because it is in use.' => 'Dieses Produkt ist bereits archiviert (seit :date). Es bleibt erhalten, weil es in Verwendung ist.',
    'This product was never used. It can be deleted permanently.' => 'Dieses Produkt wurde nie verwendet. Es kann endgültig gelöscht werden.',
    'No service, order or package change refers to it. The deletion removes the product and its catalog references listed below; it cannot be undone.' => 'Kein Dienst, keine Bestellung und kein Paketwechsel verweist darauf. Das Löschen entfernt das Produkt und die unten aufgeführten Katalogverweise; es kann nicht rückgängig gemacht werden.',
    'This product is in use and can only be archived.' => 'Dieses Produkt ist in Verwendung und kann nur archiviert werden.',
    'Services, orders or package changes refer to it:' => 'Dienste, Bestellungen oder Paketwechsel verweisen darauf:',
    'Their contracts, invoices and history need the product, so it is never deleted.' => 'Deren Verträge, Rechnungen und Verlauf benötigen das Produkt, daher wird es nie gelöscht.',
    'Archived products cannot be ordered anywhere (website, store, cart, API, bundles, package changes) and are hidden from the product lists and pickers.' => 'Archivierte Produkte können nirgends bestellt werden (Website, Shop, Warenkorb, API, Kombiangebote, Paketwechsel) und sind in den Produktlisten und Auswahlfeldern ausgeblendet.',
    'Existing services keep running and renewing at their price, can still change to other packages, and orders and invoices keep showing the product.' => 'Bestehende Dienste laufen weiter und verlängern sich zu ihrem Preis, können weiterhin in andere Pakete wechseln, und Bestellungen und Rechnungen zeigen das Produkt weiterhin an.',
    'You can restore the product at any time (it comes back inactive).' => 'Sie können das Produkt jederzeit wiederherstellen (es kommt inaktiv zurück).',
    'Contracts' => 'Verträge',
    'Open changes are still applied to their services.' => 'Offene Wechsel werden weiterhin auf ihre Dienste angewendet.',
    'Latest services' => 'Neueste Dienste',
    'Latest orders' => 'Neueste Bestellungen',
    'Catalog references' => 'Katalogverweise',
    'only this product: will be deactivated' => 'nur dieses Produkt: wird deaktiviert',
    'the product is removed from the coupon' => 'das Produkt wird aus dem Gutschein entfernt',
    'the product is removed from the sale' => 'das Produkt wird aus der Sale-Aktion entfernt',
    'the product is removed from the add-on' => 'das Produkt wird aus der Zusatzoption entfernt',
    'fewer than two components left: will be deactivated' => 'weniger als zwei Bestandteile übrig: wird deaktiviert',
    'the product is removed from the bundle' => 'das Produkt wird aus dem Kombiangebot entfernt',
    'cannot be completed with an archived product' => 'kann mit einem archivierten Produkt nicht vervollständigt werden',
    'Open carts' => 'Offene Warenkörbe',
    'the items are removed' => 'die Positionen werden entfernt',
    'customers see the item as no longer available' => 'Kunden sehen die Position als nicht mehr verfügbar',
    'Price history' => 'Preisverlauf',
    'deleted with the product' => 'wird mit dem Produkt gelöscht',
    'Context' => 'Umfeld',
    'no other package left on it' => 'kein anderes Paket mehr darauf',
    'Everything is checked again when you confirm. If the product is ordered in the meantime, it is archived instead.' => 'Beim Bestätigen wird alles erneut geprüft. Wird das Produkt in der Zwischenzeit bestellt, wird es stattdessen archiviert.',
    'The product is archived now; nothing is deleted.' => 'Das Produkt wird jetzt archiviert; nichts wird gelöscht.',
    'Delete permanently' => 'Endgültig löschen',
    ':n service|:n services' => ':n Dienst|:n Dienste',
    ':n order|:n orders' => ':n Bestellung|:n Bestellungen',
    ':n package change|:n package changes' => ':n Paketwechsel|:n Paketwechsel',
    ':n of them still running or billed|:n of them still running or billed' => 'davon :n noch aktiv oder abgerechnet|davon :n noch aktiv oder abgerechnet',
    ':n cart|:n carts' => ':n Warenkorb|:n Warenkörbe',
    ':n entry|:n entries' => ':n Eintrag|:n Einträge',
    ':n other product|:n other products' => ':n weiteres Produkt|:n weitere Produkte',
    ':n other product on sale|:n other products on sale' => ':n weiteres Produkt im Verkauf|:n weitere Produkte im Verkauf',

    // Results of a deletion or archiving
    'The product ":name" has been deleted.' => 'Das Produkt „:name“ wurde gelöscht.',
    'The product was used in the meantime (e.g. by a new order), so it has been archived instead of deleted.' => 'Das Produkt wurde in der Zwischenzeit verwendet (z. B. durch eine neue Bestellung) und wurde deshalb archiviert statt gelöscht.',
    'The product has been archived. It can no longer be ordered; existing services, orders and invoices keep it.' => 'Das Produkt wurde archiviert. Es kann nicht mehr bestellt werden; bestehende Dienste, Bestellungen und Rechnungen behalten es.',
    'The product is archived already.' => 'Das Produkt ist bereits archiviert.',
    'The product has been restored. It is inactive: activate it in the form when it should be sold again.' => 'Das Produkt wurde wiederhergestellt. Es ist inaktiv: Aktivieren Sie es im Formular, wenn es wieder verkauft werden soll.',
    'The product is not archived.' => 'Das Produkt ist nicht archiviert.',
    'Coupon ":name" applied only to this product. It has been deactivated – without products it would apply to every product, so choose new products before you activate it again.' => 'Der Gutschein „:name“ galt nur für dieses Produkt. Er wurde deaktiviert – ohne Produkte würde er für alle Produkte gelten; wählen Sie daher neue Produkte, bevor Sie ihn wieder aktivieren.',
    'Sale ":name" applied only to this product and has been deactivated.' => 'Die Sale-Aktion „:name“ galt nur für dieses Produkt und wurde deaktiviert.',
    'Add-on ":name" was offered only for this product and has been deactivated.' => 'Die Zusatzoption „:name“ wurde nur für dieses Produkt angeboten und wurde deaktiviert.',
    'Bundle ":name" has fewer than two products or categories left and has been deactivated.' => 'Das Kombiangebot „:name“ hat weniger als zwei Produkte oder Kategorien übrig und wurde deaktiviert.',

    // Permission
    'Create, edit, archive and delete products' => 'Produkte anlegen, bearbeiten, archivieren und löschen',
];
