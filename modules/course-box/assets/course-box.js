/**
 * Free training course signup tracking.
 * puppy_box_view: once per box, when it scrolls into view.
 * puppy_signup: a successful Fluent Forms submit of the course form (before the confirm click).
 * Both go to GA4 (gtag, queued in dataLayer) and AnalyticsWP with placement and page_url.
 * Forms with no [data-dh-cb] wrapper (landing page, puppy guides) use the page placement from PHP.
 */
(function () {
  var cfg = window.dhCourseBox || {};
  var formId = String(cfg.formId || 13);

  function track(event, placement) {
    var props = { placement: placement, page_url: location.href.split("#")[0] };
    try {
      window.dataLayer = window.dataLayer || [];
      var gtag =
        window.gtag ||
        function () {
          window.dataLayer.push(arguments);
        };
      gtag("event", event, props);
    } catch (e) {}
    try {
      if (
        window.AnalyticsWP &&
        typeof window.AnalyticsWP.event === "function"
      ) {
        window.AnalyticsWP.event(event, props);
      }
    } catch (e) {}
  }

  function placementOf(el) {
    var box = el && el.closest ? el.closest("[data-dh-cb]") : null;
    return box
      ? box.getAttribute("data-placement") || "other"
      : cfg.placement || "other";
  }

  function courseForms() {
    return document.querySelectorAll(
      'form[data-form_id="' + formId + '"], form.fluent_form_' + formId,
    );
  }

  function watchViews() {
    var seen = [];
    var forms = courseForms();
    for (var i = 0; i < forms.length; i++) {
      var target = forms[i].closest("[data-dh-cb]") || forms[i];
      if (seen.indexOf(target) === -1) {
        seen.push(target);
      }
    }
    seen.forEach(function (el) {
      var place = placementOf(el.querySelector("form") || el);
      if (!("IntersectionObserver" in window)) {
        track("puppy_box_view", place);
        return;
      }
      var io = new IntersectionObserver(
        function (entries) {
          entries.forEach(function (en) {
            if (en.isIntersecting) {
              track("puppy_box_view", place);
              io.disconnect();
            }
          });
        },
        { threshold: 0.4 },
      );
      io.observe(el);
    });
  }

  function watchSubmits() {
    if (!window.jQuery) {
      return;
    }
    window
      .jQuery(document)
      .on("fluentform_submission_success", function (e, data) {
        var form = data && data.form ? data.form[0] || data.form : e.target;
        if (!form || !form.getAttribute) {
          return;
        }
        var id = form.getAttribute("data-form_id");
        if (
          id !== formId &&
          !(form.classList && form.classList.contains("fluent_form_" + formId))
        ) {
          return;
        }
        track("puppy_signup", placementOf(form));
      });
  }

  /* Feature layout: the inbox preview shows the first lessons for the dog type the visitor picks. */
  function watchPicks() {
    var boxes = document.querySelectorAll(".dh-cb--feature[data-lessons]");
    Array.prototype.forEach.call(boxes, function (box) {
      var data;
      try {
        data = JSON.parse(box.getAttribute("data-lessons"));
      } catch (e) {
        return;
      }
      var label = box.querySelector(".dh-cbf__for");
      var rows = box.querySelectorAll(".dh-cbf__mail");
      box.addEventListener("change", function (e) {
        var t = e.target;
        if (!t || t.name !== "dog_type" || !data[t.value]) {
          return;
        }
        var pick = data[t.value];
        if (label) {
          label.textContent = pick.label;
        }
        Array.prototype.forEach.call(rows, function (row, i) {
          var week = pick.weeks[i];
          if (!week) {
            return;
          }
          row.querySelector(".dh-cbf__subj").textContent = week[0];
          row.querySelector(".dh-cbf__prev").textContent = week[1];
          row.classList.remove("is-new");
          void row.offsetWidth;
          row.classList.add("is-new");
        });
      });
    });
  }

  /* Course page: the dog buttons show that dog's weeks and pick the same dog in the form. */
  function watchCourseWeeks() {
    var box = document.querySelector("[data-dh-cw]");
    if (!box) {
      return;
    }
    var picks = box.querySelectorAll(".dh-cw__pick");
    var courses = box.querySelectorAll(".dh-cw__course");
    var more = box.querySelector(".dh-cw__more");
    var go = box.querySelector(".dh-cw__start");
    var labels = {};
    Array.prototype.forEach.call(picks, function (b) {
      labels[b.getAttribute("data-dog")] = b.getAttribute("data-button");
    });

    function show(dog, fromForm) {
      if (!labels[dog]) {
        return;
      }
      Array.prototype.forEach.call(picks, function (b) {
        b.setAttribute(
          "aria-pressed",
          b.getAttribute("data-dog") === dog ? "true" : "false",
        );
      });
      Array.prototype.forEach.call(courses, function (c) {
        c.hidden = c.getAttribute("data-dog") !== dog;
      });
      if (go) {
        go.textContent = labels[dog];
      }
      var forms = courseForms();
      for (var i = 0; i < forms.length; i++) {
        var radio = forms[i].querySelector(
          'input[name="dog_type"][value="' + dog + '"]',
        );
        if (radio && !fromForm && !radio.checked) {
          radio.checked = true;
          radio.dispatchEvent(new Event("change", { bubbles: true }));
        }
        var btn = forms[i].querySelector('button[type="submit"]');
        if (btn) {
          btn.textContent = labels[dog];
          btn.setAttribute("aria-label", labels[dog]);
        }
      }
    }

    Array.prototype.forEach.call(picks, function (b) {
      b.addEventListener("click", function () {
        show(b.getAttribute("data-dog"), false);
      });
    });
    document.addEventListener("change", function (e) {
      var t = e.target;
      if (t && t.name === "dog_type" && t.checked) {
        show(t.value, true);
      }
    });
    if (more) {
      more.addEventListener("click", function () {
        var open = box.classList.toggle("is-open");
        more.setAttribute("aria-expanded", open ? "true" : "false");
        more.textContent = open ? "Hide weeks 5 to 12" : "Show weeks 5 to 12";
      });
    }
    if (go) {
      go.addEventListener("click", function () {
        var on = box.querySelector('.dh-cw__pick[aria-pressed="true"]');
        if (on) {
          show(on.getAttribute("data-dog"), false);
        }
        var email = document.querySelector(
          '#course-signup input[type="email"]',
        );
        if (email) {
          setTimeout(function () {
            email.focus({ preventScroll: true });
          }, 400);
        }
      });
    }
  }

  function start() {
    watchViews();
    watchSubmits();
    watchPicks();
    watchCourseWeeks();
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", start);
  } else {
    start();
  }
})();
