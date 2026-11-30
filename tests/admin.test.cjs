const { test } = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const { JSDOM } = require("jsdom");
const { calculate, variationWeight, enrichAjax } = require("../assets/admin.js");
const cases = require("./cases.json");
const code = fs.readFileSync(path.join(__dirname, "../assets/admin.js"), "utf8");

for (const [attributes, definitions, expected] of require("./variation-cases.json")) {
	test(`poids de variation ${JSON.stringify(attributes)}`, () => {
		assert.equal(variationWeight(attributes, definitions), expected);
	});
}

for (const [price, weight, decimals, expected] of cases) {
	test(`calcul ${JSON.stringify([price, weight, decimals])}`, () => {
		assert.equal(calculate(price, weight, decimals), expected);
	});
}

function setup(productType = "simple", jquery = false, separator = ",") {
	const dom = new JSDOM(`
		<select id="product-type">
			<option>simple</option><option>variable</option><option>grouped</option><option>external</option>
		</select>
		<input name="_carotte_price_per_unit" value="12,50 €/kg">
		<input name="_carotte_unit" value="3,6 Kg">
		<p class="form-field"><input name="_regular_price" value="99"></p>
		<input name="_sale_price" value="2">
	`, { runScripts: "outside-only" });
	const { window } = dom;
	const type = window.document.querySelector("#product-type");
	type.value = productType;
	const callbacks = new Map();
	let changes = 0;
	if (jquery) {
		window.jQuery = (field) => ({
			on: (event, callback) => callbacks.set(field, callback),
			trigger: () => { changes++; },
		});
	}
	window.carottePriceCalculator = { decimals: "2", separator, invalid: "Saisie invalide", updated: "Prix calculé" };
	const field = (name) => window.document.querySelector(`[name="${name}"]`);
	const regular = field("_regular_price");
	regular.addEventListener("change", () => changes++);
	window.eval(code);
	window.document.dispatchEvent(new window.Event("DOMContentLoaded"));
	return {
		window, field, regular, type,
		notice: window.document.querySelector(".carotte-price-calculator-status"),
		changes: () => changes,
		edit(name, value, event = "input") {
			field(name).value = value;
			field(name).dispatchEvent(new window.Event(event, { bubbles: true }));
		},
		switchType(value) {
			type.value = value;
			if (jquery) callbacks.get(type)();
			else type.dispatchEvent(new window.Event("change"));
		},
	};
}

test("aucun écrasement à l'ouverture ; mise à jour au fil de la saisie", () => {
	const ui = setup();
	try {
		assert.equal(ui.regular.value, "99");
		assert.equal(ui.notice.hidden, true);
		ui.edit("_carotte_unit", "250gr");
		assert.equal(ui.regular.value, "3,13");
		assert.equal(ui.changes(), 1);
		assert.equal(ui.field("_sale_price").value, "2");
		ui.edit("_carotte_price_per_unit", "20 €/kg", "change");
		assert.equal(ui.regular.value, "5,00");
		assert.equal(ui.notice.textContent, "Prix calculé");
	} finally { ui.window.close(); }
});

function variableSetup() {
	const dom = new JSDOM(`
		<select id="product-type"><option>variable</option></select>
		<input name="_carotte_price_per_unit" value="12 €/kg">
		<div id="variable_product_options"></div>
	`, { runScripts: "outside-only", url: "http://localhost:8090/wp-admin/post.php" });
	const { window } = dom;
	const $ = require("jquery")(window);
	window.jQuery = $;
	window.carottePriceCalculator = {
		decimals: 2, separator: ",", variationInvalid: "Poids ou tarif invalide", variationUpdated: "Prix variation calculé",
	};
	const attributes = { poids: { named: true, options: { "250g": "250g", "1,2kg": "1,2kg" } } };
	function addRow() {
		const container = window.document.createElement("div");
		container.className = "woocommerce_variation";
		container.innerHTML = `<select name="attribute_poids[0]">
			<option value="">N'importe quel poids</option><option selected>250g</option><option>1,2kg</option>
			</select><input name="variable_regular_price[0]" value="99">
			<input name="variable_sale_price[0]" value="1">
			<p class="carotte-variation-price-status"></p>`;
		container.querySelector("p").dataset.carotteWeightAttributes = JSON.stringify(attributes);
		window.document.querySelector("#variable_product_options").append(container);
		return container;
	}
	const row = addRow();
	window.eval(code);
	window.document.dispatchEvent(new window.Event("DOMContentLoaded"));
	return { dom, window, $, row, addRow, price: window.document.querySelector('[name="_carotte_price_per_unit"]') };
}

test("variations chargées en AJAX, tarif parent et sélection de poids", () => {
	const ui = variableSetup();
	try {
		const field = ui.row.querySelector('[name^="variable_regular_price"]');
		ui.$("#variable_product_options").trigger("woocommerce_variations_loaded");
		assert.equal(field.value, "3,00");
		ui.price.value = "20";
		ui.price.dispatchEvent(new ui.window.Event("input", { bubbles: true }));
		assert.equal(field.value, "5,00");
		ui.$(ui.row.querySelector("select")).val("1,2kg").trigger("change");
		assert.equal(field.value, "24,00");
		assert.equal(ui.row.querySelector('[name^="variable_sale_price"]').value, "1");
		ui.$(ui.row.querySelector("select")).val("").trigger("change");
		assert.equal(field.value, "24,00");
		assert.equal(ui.row.querySelector("p").textContent, "Poids ou tarif invalide");
		const nextPage = ui.addRow();
		ui.$("#variable_product_options").trigger("woocommerce_variations_loaded");
		assert.equal(nextPage.querySelector('[name^="variable_regular_price"]').value, "5,00");
		ui.price.value = "";
		ui.price.dispatchEvent(new ui.window.Event("input"));
		assert.equal(nextPage.querySelector('[name^="variable_regular_price"]').value, "5,00");
	} finally { ui.window.close(); }
});

test("AJAX génération et sauvegarde reçoivent le tarif actuel, pas les autres actions", () => {
	for (const action of ["link_all_variations", "add_variation", "add_attributes_and_variations", "save_variations"]) {
		const result = new URLSearchParams(enrichAjax(`action=woocommerce_${action}&security=test&post_id=10`, "12,50 €/kg"));
		assert.equal(result.get("carotte_price_per_unit"), "12,50 €/kg");
		assert.equal(result.get("security"), "test");
	}
	assert.equal(enrichAjax("action=woocommerce_load_variations", "12"), "action=woocommerce_load_variations");
	assert.equal(new URLSearchParams(enrichAjax("action=woocommerce_save_variations", "")).get("carotte_price_per_unit"), "");
});

test("prefilter limité à admin-ajax.php de la même origine", () => {
	const ui = variableSetup();
	try {
		const captured = [];
		// Inspect data at the transport layer, after all prefilters have run.
		ui.$.ajaxTransport("+*", (options) => ({
			send(headers, complete) { captured.push(options.data); complete(200, "OK", { text: "" }); },
			abort() {},
		}));
		ui.$.ajax({ url: "/wp-admin/admin-ajax.php", type: "POST", data: { action: "woocommerce_link_all_variations", post_id: 5 } });
		assert.equal(new URLSearchParams(captured[0]).get("carotte_price_per_unit"), "12 €/kg");
		ui.$.ajax({ url: "https://example.org/wp-admin/admin-ajax.php", type: "POST", data: { action: "woocommerce_link_all_variations" } });
		assert.equal(new URLSearchParams(captured[1]).has("carotte_price_per_unit"), false);
		ui.$.ajax({ url: "/other.php", type: "POST", data: { action: "woocommerce_link_all_variations" } });
		assert.equal(new URLSearchParams(captured[2]).has("carotte_price_per_unit"), false);
	} finally { ui.window.close(); }
});

test("une saisie invalide ne vide ni ne remplace le prix", () => {
	const ui = setup();
	try {
		ui.edit("_carotte_unit", "panier");
		assert.equal(ui.regular.value, "99");
		assert.equal(ui.notice.textContent, "Saisie invalide");
		assert.equal(ui.changes(), 0);
		ui.edit("_carotte_unit", "");
		assert.equal(ui.regular.value, "99");
	} finally { ui.window.close(); }
});

for (const type of ["variable", "grouped", "external"]) {
	test(`prix parent ${type} inchangé ; retour vers simple pris en compte`, () => {
		const ui = setup(type);
		try {
			ui.edit("_carotte_unit", "500 g");
			assert.equal(ui.regular.value, "99");
			assert.equal(ui.notice.hidden, true);
			ui.switchType("simple");
			assert.equal(ui.regular.value, "6,25");
			ui.switchType(type);
			ui.edit("_carotte_price_per_unit", "100");
			assert.equal(ui.regular.value, "6,25");
			assert.equal(ui.notice.hidden, true);
		} finally { ui.window.close(); }
	});
}

test("événements WooCommerce jQuery et séparateur point", () => {
	const ui = setup("variable", true, ".");
	try {
		ui.switchType("simple");
		assert.equal(ui.regular.value, "45.00");
		assert.equal(ui.changes(), 1);
		ui.edit("_carotte_unit", "3,6 kg");
		assert.equal(ui.changes(), 1);
	} finally { ui.window.close(); }
});

test("l'initialisation WooCommerce ne recalcule pas un simple à l'ouverture", () => {
	const ui = setup("simple", true);
	try {
		ui.switchType("simple");
		assert.equal(ui.regular.value, "99");
		assert.equal(ui.changes(), 0);
		assert.equal(ui.notice.hidden, true);
	} finally { ui.window.close(); }
});

test("absence des champs du thème : aucune erreur", () => {
	const dom = new JSDOM("", { runScripts: "outside-only" });
	try {
		dom.window.eval(code);
		dom.window.document.dispatchEvent(new dom.window.Event("DOMContentLoaded"));
		assert.equal(dom.window.document.querySelector(".carotte-price-calculator-status"), null);
	} finally { dom.window.close(); }
});
