/**
 * Course page (/dog-training-course/): one dog pick drives the whole page.
 * Picking a dog in the form, the week tabs, or the closing buttons shows that dog's first emails
 * and 12 weeks, names the course on every button, and checks the same dog in the sign-up form.
 */
(function () {
  function start() {
    var root = document.querySelector("[data-dh-cl]");
    if (!root) {
      return;
    }
    var courses;
    try {
      courses = JSON.parse(root.getAttribute("data-courses"));
    } catch (e) {
      return;
    }
    var signup = document.getElementById("course-signup");
    var tabs = root.querySelectorAll(".dh-cl-tab");
    var panels = root.querySelectorAll("[data-cl-panel]");
    var notes = root.querySelectorAll(".dh-cl-note");
    var label = root.querySelector("[data-cl-label]");
    var ctas = root.querySelectorAll("[data-cl-cta]");
    var calm =
      window.matchMedia &&
      window.matchMedia("(prefers-reduced-motion: reduce)").matches;

    function each(list, fn) {
      Array.prototype.forEach.call(list, fn);
    }

    function replay(el) {
      el.classList.remove("is-new");
      void el.offsetWidth;
      el.classList.add("is-new");
    }

    function show(dog, fromForm) {
      var course = courses[dog];
      if (!course) {
        return;
      }
      var changed = root.getAttribute("data-dog") !== dog;
      root.setAttribute("data-dog", dog);
      each(tabs, function (t) {
        t.setAttribute(
          "aria-pressed",
          t.getAttribute("data-cl-dog") === dog ? "true" : "false",
        );
      });
      each(panels, function (p) {
        var on = p.getAttribute("data-cl-panel") === dog;
        p.hidden = !on;
        if (on && changed) {
          replay(p);
        }
      });
      if (label) {
        label.textContent = course.label;
      }
      each(notes, function (n, i) {
        var mail = course.first[i];
        if (!mail) {
          return;
        }
        n.querySelector(".dh-cl-note__subj").textContent = mail[0];
        n.querySelector(".dh-cl-note__prev").textContent = mail[1];
        if (changed) {
          replay(n);
        }
      });
      each(ctas, function (c) {
        c.textContent = course.button;
      });
      if (!signup) {
        return;
      }
      var radio = signup.querySelector(
        'input[name="dog_type"][value="' + dog + '"]',
      );
      if (radio && !fromForm && !radio.checked) {
        radio.checked = true;
        radio.dispatchEvent(new Event("change", { bubbles: true }));
      }
      var send = signup.querySelector('button[type="submit"]');
      if (send && radio && radio.checked) {
        send.textContent = course.button;
        send.setAttribute("aria-label", course.button);
      }
    }

    function goToForm() {
      if (!signup) {
        return;
      }
      signup.scrollIntoView({
        behavior: calm ? "auto" : "smooth",
        block: "start",
      });
      var email = signup.querySelector('input[type="email"]');
      if (email) {
        setTimeout(
          function () {
            email.focus({ preventScroll: true });
          },
          calm ? 0 : 500,
        );
      }
    }

    each(tabs, function (t) {
      t.addEventListener("click", function () {
        show(t.getAttribute("data-cl-dog"), false);
      });
    });
    root.addEventListener("change", function (e) {
      var t = e.target;
      if (t && t.name === "dog_type" && t.checked) {
        show(t.value, true);
      }
    });
    each(root.querySelectorAll("[data-cl-go]"), function (a) {
      a.addEventListener("click", function (e) {
        e.preventDefault();
        show(
          a.getAttribute("data-cl-dog") || root.getAttribute("data-dog"),
          false,
        );
        goToForm();
      });
    });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", start);
  } else {
    start();
  }
})();
