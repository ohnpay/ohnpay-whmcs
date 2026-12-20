/**
 * Opens OhnPay's checkout in the invoice, as a modal or inline. PayButton prints
 * this after the pay form and calls it with its settings.
 *
 * The form works without it: whatever fails here, the customer goes to OhnPay's
 * own page. What the checkout reports only says when to look: the server reads
 * the result from OhnPay when the browser opens `returnUrl`.
 */
function ohnpayCheckout(settings) {
  "use strict";

  var SDK_URL = "https://js.ohnpay.com/v1/ohnpay.js";
  /** Long enough to see that the payment went through. */
  var SHOW_RESULT_MS = 2000;

  var form = document.getElementById(settings.formId);
  var frame = document.getElementById(settings.formId + "-frame");
  var message = document.getElementById(settings.formId + "-message");
  if (!form || !window.fetch) return;

  var button = form.querySelector("button");

  form.addEventListener("submit", function (event) {
    event.preventDefault();
    button.disabled = true;
    message.textContent = "";

    var body = new FormData(form);
    body.append("embed", "1");
    fetch(form.getAttribute("action"), { method: "POST", body: body, credentials: "same-origin" })
      .then(function (response) {
        return response.json();
      })
      .then(open, function () {
        // Sends the form itself, which asks the server to redirect.
        form.submit();
      });
  });

  function open(answer) {
    if (answer.message) {
      message.textContent = answer.message;
      button.disabled = false;
    } else if (!answer.paymentUrl) {
      location.assign(answer.returnUrl);
    } else {
      loadSdk(
        function () {
          show(answer);
        },
        function () {
          location.assign(answer.paymentUrl);
        },
      );
    }
  }

  function show(answer) {
    var status = null;
    var isInline = settings.mode === "inline";

    function leave() {
      location.assign(answer.paymentUrl);
    }

    var options = {
      paymentUrl: answer.paymentUrl,
      mode: settings.mode,
      onStatus: function (event) {
        status = event.status;
        // In REVIEW the checkout itself tells the customer to wait.
        if (status === "PAID" || status === "EXPIRED" || status === "CANCELLED") {
          setTimeout(function () {
            location.assign(answer.returnUrl);
          }, SHOW_RESULT_MS);
        }
      },
      onClose: function () {
        if (status === null || status === "PENDING") {
          button.disabled = false;
        } else {
          location.assign(answer.returnUrl);
        }
      },
      // Such as a site that may not embed the checkout.
      onError: leave,
    };
    if (isInline) {
      options.container = frame;
      frame.hidden = false;
      form.hidden = true;
    }

    try {
      window.OhnPay({ locale: settings.locale }).checkout(options);
    } catch (error) {
      leave();
    }
  }

  function loadSdk(onReady, onFailure) {
    if (window.OhnPay) {
      onReady();
      return;
    }

    var script = document.createElement("script");
    script.src = SDK_URL;
    script.onload = onReady;
    script.onerror = onFailure;
    document.head.appendChild(script);
  }
}
