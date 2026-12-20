// checkout.js against a small stand-in for the browser. Run: node --test tests/
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { runInNewContext } from "node:vm";

const source = readFileSync(new URL("../modules/gateways/ohnpay/assets/checkout.js", import.meta.url), "utf8");
const PAYMENT_URL = "https://checkout.ohnpay.com/p/txn_1";
const RETURN_URL = "https://billing.example/return";

/** Load the page with one pay form and press its button. */
async function press({ mode = "modal", answer = { paymentUrl: PAYMENT_URL, returnUrl: RETURN_URL }, fails = {} } = {}) {
  const page = { went: [], sentForm: 0, checkout: null };
  const button = { disabled: false };
  const elements = {
    pay: {
      hidden: false,
      querySelector: () => button,
      getAttribute: () => "/callback",
      addEventListener: (_, listener) => (page.submit = listener),
      submit: () => page.sentForm++,
    },
    "pay-frame": { hidden: true },
    "pay-message": { textContent: "" },
  };
  const window = { fetch: true };
  const context = {
    window,
    document: {
      getElementById: (id) => elements[id],
      createElement: () => ({}),
      head: {
        appendChild(script) {
          if (fails.sdk) return script.onerror();
          window.OhnPay = () => ({
            checkout(options) {
              if (fails.checkout) throw new Error("invalid_payment_url");
              page.checkout = options;
            },
          });
          script.onload();
        },
      },
    },
    location: { assign: (url) => page.went.push(url) },
    FormData: class {
      append(name, value) {
        page.sent = { [name]: value };
      }
    },
    fetch: async () => {
      if (fails.network) throw new Error("offline");
      return { json: async () => answer };
    },
    setTimeout: (work) => work(),
  };

  runInNewContext(`${source}\nohnpayCheckout({ formId: "pay", mode: ${JSON.stringify(mode)}, locale: "th" });`, context);
  page.submit({ preventDefault() {} });
  await new Promise((resolve) => setImmediate(resolve));
  return { page, button, elements };
}

test("a modal opens over the invoice, and a paid one goes back through the server", async () => {
  const { page } = await press();
  assert.deepEqual(page.sent, { embed: "1" });
  assert.equal(page.checkout.mode, "modal");
  assert.equal(page.checkout.container, undefined);
  page.checkout.onStatus({ status: "PENDING" });
  page.checkout.onStatus({ status: "VERIFYING" });
  assert.deepEqual(page.went, []);
  page.checkout.onStatus({ status: "PAID" });
  assert.deepEqual(page.went, [RETURN_URL]);
});

test("inline takes the place of the button", async () => {
  const { page, elements } = await press({ mode: "inline" });
  assert.equal(page.checkout.container, elements["pay-frame"]);
  assert.equal(elements["pay-frame"].hidden, false);
  assert.equal(elements.pay.hidden, true);
});

test("a customer who closes before paying can press again; after a slip the invoice is read again", async () => {
  const { page, button } = await press();
  page.checkout.onStatus({ status: "PENDING" });
  page.checkout.onClose();
  assert.equal(button.disabled, false);
  assert.deepEqual(page.went, []);
  page.checkout.onStatus({ status: "REVIEW" });
  page.checkout.onClose();
  assert.deepEqual(page.went, [RETURN_URL]);
});

test("whatever keeps the checkout from opening sends the customer to OhnPay's page", async () => {
  const refused = await press();
  refused.page.checkout.onError({ code: "origin_not_allowed" });
  assert.deepEqual(refused.page.went, [PAYMENT_URL]);
  assert.deepEqual((await press({ fails: { sdk: true } })).page.went, [PAYMENT_URL]);
  assert.deepEqual((await press({ fails: { checkout: true } })).page.went, [PAYMENT_URL]);
  assert.equal((await press({ fails: { network: true } })).page.sentForm, 1);
});

test("a message is shown, and a paid invoice is opened", async () => {
  const told = await press({ answer: { message: "รอสักครู่" } });
  assert.equal(told.elements["pay-message"].textContent, "รอสักครู่");
  assert.equal(told.button.disabled, false);
  assert.deepEqual((await press({ answer: { returnUrl: RETURN_URL } })).page.went, [RETURN_URL]);
});
