# Contributing to the MCP Adapter canonical plugin

Thank you for your interest in contributing to the MCP Adapter canonical plugin! This contains all the documentation for getting started and contributing to the plugin and will eventually be a part of the [AI Team Handbook](https://make.wordpress.org/ai/handbook/).

## How to Contribute

Please [report (non-security) issues](https://github.com/WordPress/mcp-adapter/issues) and [open pull requests](https://github.com/WordPress/mcp-adapter/pulls) on GitHub. See below for information on reporting potential [security/privacy vulnerabilities](#reporting-security-issues).

Join the `#core-ai` channel [on WordPress Slack](http://wordpress.slack.com) ([sign up here](http://chat.wordpress.org)).

## Coding standards

In general, all code must follow the [WordPress Coding Standards and best practices](https://developer.wordpress.org/coding-standards/).

We include [several tools](#useful-commands) to help ensure your code meets these standards.

## Guidelines

- As with all WordPress projects, we want to ensure a welcoming environment for everyone. With that in mind, all contributors are expected to follow our [Code of Conduct](https://make.wordpress.org/handbook/community-code-of-conduct/).

- All WordPress projects are [licensed under the GPLv2+](/LICENSE), and all contributions to Gutenberg will be released under the GPLv2+ license. You maintain copyright over any contribution you make, and by submitting a pull request, you are agreeing to release that contribution under the GPLv2+ license.

## Experimental APIs

Some PHP symbols, filters, and configuration keys carry an `@experimental` tag in their docblock, next to `@since`. They are not covered by the backward-compatibility promise. They may change or be removed in a minor release, with a `CHANGELOG.md` entry under "Changed". Everything without the tag keeps the usual contract: the public class surface, the extension points, and the emitted wire output.

The wire output of an MCP protocol extension follows the specification of that extension, not the adapter's version numbers. When an extension's specification changes, the adapter may change its output in a minor release.

Mark new experimental code with `@experimental` and `@since n.e.x.t`. Do not put experimental code in a separate namespace: graduating it would then mean moving classes. An `@experimental` tag can be removed once the API has served for one minor release with no change.

## Reporting Security Issues

Please see [SECURITY.md](SECURITY.md).

## Local Setup

### Prerequisites

- Node.js 24.15+ (NVM recommended)
- Docker
- Git
- Composer (if you prefer to run the Composer tools locally)

You can use Docker and the `wp-env` tool to set up a local development environment, instead of manually installing the specific testing versions of WordPress, PHP, and Composer. For more information, see the [wp-env documentation](https://developer.wordpress.org/block-editor/packages/packages-env/).

### Installation

1. Clone the repository:

   ```bash
   git clone https://github.com/WordPress/mcp-adapter.git
   ```

2. Change into the project folder and install the development dependencies:

   ```bash
   ## If you're using NVM, make sure to use the correct Node.js version:
   nvm use

   ## Then install the NPM dependencies:
   npm install

   # If you are using Composer locally, also run:
   composer install
   ```

3. Start the local development environment:
   ```bash
   npm run wp-env start
   ```

The WordPress development site will be available at http://localhost:8888 and the WP Admin Dashboard will be available at http://localhost:8888/wp-admin/. You can log in to the admin using the username `admin` and password `password`.

### Useful Commands

#### Installing Dependencies

- `composer install`: Install PHP dependencies.
- `npm install`: Install JavaScript dependencies.

#### Accessing the Local Environment

- `npm run wp-env start`: Start the local development environment.
- `npm run wp-env stop`: Stop the local development environment.
- `npm run wp-env:cli -- YOUR_CMD_HERE`: Run WP-CLI commands in the local environment.

For more information on using `wp-env`, see the [wp-env documentation](https://developer.wordpress.org/block-editor/packages/packages-env/).

#### Linting and Formatting

- `npm run lint:php`: Runs PHPCS linting on the PHP code.
- `npm run lint:php:fix`: Autofixes PHPCS linting issues.
- `npm run lint:php:stan`: Runs PHPStan static analysis on the PHP code.
- `npm run format`: Formats non-PHP files using Prettier.

### Running Tests

PHPUnit tests can be run using the following command:

```bash
npm run test:php
```

For detailed testing instructions including running specific tests, generating coverage reports, and troubleshooting, see the **[Testing Guide](docs/guides/testing.md)**.

### Building the plugin for distribution

To build the plugin for distribution, you can use the following command:

```bash
# IMPORTANT!: Make sure you've cleaned up any dev-dependencies from Composer first:
composer install --no-dev

npm run plugin-zip
```

## Merging PRs

All members of the [mcp-adapter-maintainers team](https://github.com/orgs/WordPress/teams/mcp-adapter-maintainers) within the WordPress org on GitHub have the ability to review and merge PRs.  If you are not a maintainer but have reviewed a PR and are confident in the code, approve the PR and comment pinging @wordpress/mcp-adapter-maintainers or a specific maintainer who has been involved in the PR.  Once a maintainer confirms there are no objections, the maintainer will merge the PR into `trunk`.

Please make use of the [Props Bot](https://github.com/WordPress/mcp-adapter/blob/trunk/.github/workflows/props-bot.yml) comment on PRs to copy Co-Authored-By lines into the squash merge commit description.  A quick check to ensure those propped contributed helpfully to the PR or linked issues is preferred, but not required (aka a straight copy/paste is fine).

Most PRs will be automatically assigned a release milestone, but please make sure your merged PR was assigned one.  Doing so creates the historical legacy of what code landed when, and makes it possible for all project contributors (even non-technical ones) to access this information.

## Joining the mcp-adapter-maintainers team

If you have 2-3 meaningful accepted contributions, ask in the [#core-ai Slack channel](https://wordpress.slack.com/archives/C08TJ8BPULS) to get added to a specific section of the CODEOWNERS file so you're auto-assigned for PR reviews.

If you have 3-5 meaningful PR reviews after being added to CODEOWNERS, ask in the [#core-ai Slack channel](https://wordpress.slack.com/archives/C08TJ8BPULS) to get added to the mcp-adapter-maintainers team.

## Closing PRs

Sometimes, a PR may not be mergeable, no matter how much additional effort is applied to it (e.g. out of scope).  In these cases, it’s best to communicate with the contributor graciously while describing why the PR was closed, this encourages productive future involvement.

Make sure to:

1. Thank the contributor for their time and effort.
2. Fully explain the reasoning behind the decision to close the PR.
3. Link to as much supporting documentation as possible.

If you’d like a template to follow:

> Thanks \_\_\_\_ for the time you’ve spent on this PR.
>
> I’m closing this PR because \_\_\_\_. To clarify further, \_\_\_\_.
>
> For more details, please see \_\_\_\_ and \_\_\_\_.
