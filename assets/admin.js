(function () {
	"use strict";

	const kg = "(?:kg|kilos?|kilogrammes?|kilograms?)";
	const grams = "(?:g|gr|grammes?|grams?)";

	function parse(value, weight) {
		const normalized = String(value).trim().replace(/[\s\u00a0\u202f]+/gu, " ");
		const suffix = weight
			? "(" + kg + "|" + grams + ")?"
			: "(?:(?:€|eur(?:os?)?)?\\s*(?:(?:/|par)\\s*" + kg + ")?)";
		const match = normalized.match(
			new RegExp("^\\s*([0-9]+(?:[.,][0-9]+)?)\\s*" + suffix + "\\s*$", "iu"),
		);
		if (!match) return null;
		let amount = Number(match[1].replace(",", "."));
		if (!Number.isFinite(amount) || amount < 0 || (weight && amount <= 0)) return null;
		if (weight && match[2] && new RegExp("^" + grams + "$", "iu").test(match[2])) {
			amount /= 1000;
		}
		return amount;
	}

	function calculate(price, weight, decimals = 2) {
		price = parse(price, false);
		weight = parse(weight, true);
		if (price === null || weight === null) return null;
		decimals = Math.max(0, Math.min(8, Number(decimals)));
		const total = price * weight;
		const factor = 10 ** decimals;
		if (!Number.isFinite(total) || !Number.isFinite(total * factor)) return null;
		return (
			Math.floor(total * factor + 0.5 + Number.EPSILON * Math.max(1, total * factor)) /
			factor
		).toFixed(decimals);
	}

	function variationWeight(attributes, definitions) {
		const candidates = Object.entries(definitions).filter(([, definition]) =>
			definition.named || Object.values(definition.options).some(
				(label) => parse(label, true) !== null && /[a-z]/iu.test(label),
			),
		);
		if (candidates.length !== 1) return null;
		const [key, definition] = candidates[0];
		const selected = attributes[key];
		if (!selected || !Object.hasOwn(definition.options, selected)) return null;
		const label = String(definition.options[selected]);
		if (!definition.named && !/[a-z]/iu.test(label)) return null;
		return parse(label, true) === null ? null : label;
	}

	// Only enrich existing WooCommerce actions, never send the tariff elsewhere.
	function enrichAjax(data, price) {
		const params = new URLSearchParams(data);
		const actions = [
			"woocommerce_link_all_variations", "woocommerce_add_variation",
			"woocommerce_add_attributes_and_variations", "woocommerce_save_variations",
		];
		if (!actions.includes(params.get("action"))) return data;
		params.set("carotte_price_per_unit", price);
		return params.toString();
	}

	if (typeof module !== "undefined" && module.exports) {
		module.exports = { calculate, variationWeight, enrichAjax };
	}
	if (typeof document === "undefined") return;

	function init() {
		const config = window.carottePriceCalculator;
		const price = document.querySelector('input[name="_carotte_price_per_unit"]');
		const weight = document.querySelector('input[name="_carotte_unit"]');
		const regular = document.querySelector('input[name="_regular_price"]');
		const type = document.querySelector("#product-type");
		if (!config || !price || !type) return;

		const notice = document.createElement("p");
		notice.className = "form-field carotte-price-calculator-status";
		notice.setAttribute("role", "status");
		notice.setAttribute("aria-live", "polite");
		notice.hidden = true;
		if (regular) regular.closest(".form-field").after(notice);

		function setPrice(field, total) {
			const formatted = total.replace(".", config.separator);
			if (field.value === formatted) return;
			field.value = formatted;
			if (window.jQuery) window.jQuery(field).trigger("change");
			else field.dispatchEvent(new Event("change", { bubbles: true }));
		}

		function updateVariations() {
			if (type.value !== "variable") return;
			for (const row of document.querySelectorAll(".woocommerce_variation")) {
				const field = row.querySelector('input[name^="variable_regular_price["]');
				const status = row.querySelector("[data-carotte-weight-attributes]");
				if (!field || !status) continue;
				const attributes = {};
				for (const select of row.querySelectorAll('select[name^="attribute_"]')) {
					attributes[select.name.slice(10).split("[")[0]] = select.value;
				}
				const definitions = JSON.parse(status.dataset.carotteWeightAttributes);
				const selectedWeight = variationWeight(attributes, definitions);
				const total = selectedWeight === null ? null : calculate(price.value, selectedWeight, config.decimals);
				status.textContent = total === null ? config.variationInvalid : config.variationUpdated;
				if (total !== null) setPrice(field, total);
			}
		}

		function update() {
			if (type.value !== "simple") {
				notice.hidden = true;
				updateVariations();
				return;
			}
			if (!weight || !regular) return;
			const total = calculate(price.value, weight.value, config.decimals);
			notice.hidden = false;
			if (total === null) {
				notice.textContent = config.invalid;
				return;
			}
			notice.textContent = config.updated;
			setPrice(regular, total);
		}

		for (const field of [price, weight].filter(Boolean)) {
			field.addEventListener("input", update);
			field.addEventListener("change", update);
		}
		let previousType = type.value;
		function typeChanged() {
			if (previousType === type.value) return;
			previousType = type.value;
			update();
		}
		// WooCommerce also triggers this event through jQuery.
		if (window.jQuery) window.jQuery(type).on("change", typeChanged);
		else type.addEventListener("change", typeChanged);

		document.addEventListener("change", (event) => {
			if (event.target.matches('.woocommerce_variation select[name^="attribute_"]')) updateVariations();
		});
		if (window.jQuery) {
			// WooCommerce's row listeners are jQuery events, including after pagination.
			window.jQuery(document).on("woocommerce_variations_loaded woocommerce_variations_added", updateVariations);
			window.jQuery(document).on("change", '.woocommerce_variation select[name^="attribute_"]', updateVariations);
			if (window.jQuery.ajaxPrefilter) {
				window.jQuery.ajaxPrefilter((options) => {
					if (type.value !== "variable" || typeof options.data !== "string") return;
					const url = new URL(options.url, window.location.href);
					if (url.origin !== window.location.origin || !url.pathname.endsWith("/admin-ajax.php")) return;
					options.data = enrichAjax(options.data, price.value);
				});
			}
		}
	}

	if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init, { once: true });
	else init();
})();
