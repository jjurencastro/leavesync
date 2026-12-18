"""Browser smoke tests for a deployed LeaveSync instance.

Run with --role guest, employee, manager, hr, or admin. Authenticated runs
require an interactive browser login; credentials are never entered here.
"""

import argparse
import sys
from urllib.parse import urlparse

from selenium import webdriver
from selenium.common.exceptions import TimeoutException, WebDriverException
from selenium.webdriver.common.by import By
from selenium.webdriver.support import expected_conditions as EC
from selenium.webdriver.support.ui import WebDriverWait


DEFAULT_URL = "https://leavesync.up.railway.app"
PROTECTED = [
    "/dashboard", "/new-request", "/my-requests", "/team-requests",
    "/device-requests", "/my-info", "/settings", "/admin",
    "/admin/leave-requests", "/admin/policies", "/admin/integrations",
    "/admin/create-employee", "/admin/manage-users", "/admin/device-requests",
    "/hr", "/hr/leave-requests", "/hr/employees", "/hr/device-requests",
]
COMMON_PAGES = [
    ("/my-info", "#details-table"),
    ("/settings", "#devices-table"),
]
EMPLOYEE_PAGES = [
    ("/dashboard", "#requests-table"),
    ("/new-request", "#leave-form"),
    ("/my-requests", "#requests-table"),
]
PAGES = {
    "employee": EMPLOYEE_PAGES + COMMON_PAGES,
    "manager": EMPLOYEE_PAGES + [
        ("/team-requests", "#requests-table"),
        ("/device-requests", "#pending-devices-table"),
    ] + COMMON_PAGES,
    "hr": [
        ("/hr", "h1"),
        ("/hr/leave-requests", "#leave-requests-table"),
        ("/hr/employees", "#employee-table"),
        ("/hr/device-requests", "#pending-devices-table"),
    ] + COMMON_PAGES,
    "admin": [
        ("/admin", "#admin-stats-grid"),
        ("/admin/leave-requests", "#leave-requests-table"),
        ("/admin/create-employee", "#create-user-form"),
        ("/admin/manage-users", "#manage-users-table"),
        ("/admin/device-requests", "#pending-devices-table"),
        ("/admin/policies", "#policy-table"),
        ("/admin/integrations", "#client-form"),
    ] + COMMON_PAGES,
}
FORBIDDEN = {
    "employee": ["/admin", "/hr", "/team-requests", "/device-requests"],
    "manager": ["/admin", "/hr"],
    "hr": ["/admin", "/new-request"],
    "admin": ["/hr", "/new-request"],
}
LANDING = {"employee": "/dashboard", "manager": "/dashboard", "hr": "/hr", "admin": "/admin"}


def current_path(driver):
    return urlparse(driver.current_url).path


def profile(driver):
    return driver.execute_async_script("""
        const done = arguments[arguments.length - 1];
        fetch('/api/auth.php?action=profile', {credentials: 'same-origin'})
            .then(response => response.json())
            .then(done)
            .catch(error => done({success: false, message: String(error)}));
    """)


def run_check(name, callback, failures):
    try:
        callback()
    except (AssertionError, TimeoutException, WebDriverException) as error:
        failures.append(name)
        print(f"FAIL {name}: {type(error).__name__}: {error}", flush=True)
    else:
        print(f"PASS {name}", flush=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--role", required=True, choices=["guest", *PAGES])
    parser.add_argument("--url", default=DEFAULT_URL, help="LeaveSync base URL")
    parser.add_argument("--headless", action="store_true", help="Guest checks only")
    args = parser.parse_args()
    if args.headless and args.role != "guest":
        parser.error("Authenticated tests require a visible browser for manual login.")

    parsed = urlparse(args.url)
    if parsed.scheme not in ("http", "https") or not parsed.netloc or parsed.path not in ("", "/") or parsed.query or parsed.fragment:
        parser.error("--url must be a base URL such as https://example.com")
    base = args.url.rstrip("/")
    options = webdriver.ChromeOptions()
    if args.headless:
        options.add_argument("--headless=new")
    driver = webdriver.Chrome(options=options)
    driver.set_window_size(1280, 900)
    wait = WebDriverWait(driver, 15)
    failures = []

    try:
        if args.role == "guest":
            def check_guest(route):
                driver.get(base + route)
                assert current_path(driver) == "/login", f"Expected /login, got {current_path(driver)}"
                wait.until(EC.visibility_of_element_located((By.ID, "login-form")))

            for route in PROTECTED:
                run_check(f"guest cannot open {route}", lambda route=route: check_guest(route), failures)

            def check_login_validation():
                driver.get(base + "/login")
                driver.find_element(By.CSS_SELECTOR, '#login-form button[type="submit"]').click()
                assert not driver.execute_script("return document.getElementById('login-form').checkValidity()")
                assert current_path(driver) == "/login"

            run_check("empty login is rejected", check_login_validation, failures)
        else:
            driver.get(base + "/login")
            print(f"Log in as a test {args.role} in the browser, including MFA/device approval if needed.")
            input("Once the correct dashboard is visible, press Enter here to begin: ")
            result = profile(driver)
            if not result.get("success") or (result.get("data") or {}).get("role") != args.role:
                print("FAIL login: expected an authenticated account with role", args.role)
                return 1

            def check_page(route, selector):
                driver.get(base + route)
                assert current_path(driver) == route, f"Expected {route}, got {current_path(driver)}"
                wait.until(EC.presence_of_element_located((By.CSS_SELECTOR, selector)))

            for route, selector in PAGES[args.role]:
                run_check(f"{args.role} page {route}", lambda route=route, selector=selector: check_page(route, selector), failures)

            def check_forbidden(route):
                driver.get(base + route)
                assert current_path(driver) == LANDING[args.role], (
                    f"Expected redirect to {LANDING[args.role]}, got {current_path(driver)}"
                )

            for route in FORBIDDEN[args.role]:
                run_check(f"{args.role} cannot open {route}", lambda route=route: check_forbidden(route), failures)

            if args.role in ("employee", "manager"):
                def check_empty_leave_form():
                    driver.get(base + "/new-request")
                    form = wait.until(EC.presence_of_element_located((By.ID, "leave-form")))
                    assert not driver.execute_script("return arguments[0].checkValidity()", form)

                run_check("empty leave request is invalid", check_empty_leave_form, failures)
            if args.role == "admin":
                def check_empty_hris_form():
                    driver.get(base + "/admin/integrations")
                    form = wait.until(EC.presence_of_element_located((By.ID, "client-form")))
                    assert not driver.execute_script("return arguments[0].checkValidity()", form)

                run_check("empty HRIS registration is invalid", check_empty_hris_form, failures)

        print(f"\n{len(failures)} check(s) failed.")
        return 1 if failures else 0
    finally:
        driver.quit()


if __name__ == "__main__":
    sys.exit(main())
