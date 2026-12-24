# Security policy

Please do not disclose vulnerabilities in a public issue. Report them privately
through GitHub Security Advisories in `push-in/pam`, with a minimal
reproduction, the affected versions and the expected impact.

Only the latest pam-symfony-runtime release receives fixes. Keep PAM, PHP and
the `symfony/*` packages on releases that still get security fixes.

State that leaks from one request to the next in the same worker (a security
token, a session, request input) is a vulnerability: report it privately.
