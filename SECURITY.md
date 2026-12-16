# Security Policy

## Supported Versions

Security fixes are released for the latest `4.x` release line only. Please upgrade before reporting an issue against an older version.

| Version | Supported |
| ------- | --------- |
| 4.x     | Yes       |
| < 4.0   | No        |

## Reporting a Vulnerability

Do not open a public issue or pull request for a security vulnerability.

Report it privately through GitHub: <https://github.com/ctidigital/magento2-configurator/security/advisories/new>

Please include:

- The affected version(s) of `ctidigital/magento2-configurator`
- What an attacker can do, who can do it (anonymous, customer, admin) and through which component or command
- Steps to reproduce

## Disclosure

Once a fix is tagged and visible on Packagist, we publish a GitHub security advisory for the `ctidigital/magento2-configurator` Composer package (crediting the reporter as "Finder"), so that `composer audit` and Dependabot warn affected users.
