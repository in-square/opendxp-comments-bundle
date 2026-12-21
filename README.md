# InSquare OpenDXP Comments Bundle

Comments and threaded discussions for configurable OpenDXP data object classes. The bundle provides moderation, a paginated public API, Symfony Forms, Twig fragments and email notifications. Installations control their own layout, CSS and JavaScript.

## Installation

Requires PHP 8.3 or later, Symfony 7.4, and OpenDXP 1.5.9 or later in the 1.x series with Admin Classic. Use a configured OpenDXP application with MySQL 8.0+ or MariaDB 10.11+ and working Symfony sessions and CSRF protection.

Once the package is listed on Packagist, install it from the application directory:

```sh
composer require in-square/opendxp-comments-bundle
```

For a GitHub installation without Packagist, add the actual repository URL to the application's Composer configuration first:

```sh
composer config repositories.insquare-comments vcs https://github.com/OWNER/REPOSITORY.git
composer require in-square/opendxp-comments-bundle
```

Composer selects a tagged release. Use the actual development branch constraint if you need to install an untagged checkout. For a local checkout, use `composer config repositories.insquare-comments path ../opendxp-comments-bundle` with the path to the standalone bundle.

Add the bundle entry to the application's `config/bundles.php` if it is not already registered:

```php
InSquare\OpendxpCommentsBundle\InSquareOpendxpCommentsBundle::class => ['all' => true],
```

Import the routes in `config/routes.yaml`:

```yaml
in_square_opendxp_comments:
    resource: '@InSquareOpendxpCommentsBundle/Resources/config/pimcore/routing.yaml'
```

Install the class definition, storage folder, and permissions, then install the admin assets:

```sh
bin/console opendxp:bundle:install InSquareOpendxpCommentsBundle
bin/console assets:install public
```

Set `enabled_classes` in `config/packages/in_square_opendxp_comments.yaml` to the data object classes that accept comments. An empty list enables no classes.

```yaml
in_square_opendxp_comments:
    enabled_classes: [Product]
    comments_root_path: /comments
    moderate_guests: true
    moderate_users: true
    notify_admins: true
    auto_publish_parent_on_admin_reply: true
    shared_discussion: false
    disable_replies_for: []
    max_content_length: 5000
    rate_limit: 5
    admin_signature: null
```

`rate_limit: 5` allows five public submission attempts per minute per client IP address, across comments and replies. The submission endpoint counts attempts before validating the form, so invalid submissions count as well. If the quota is exhausted, the API responds with HTTP `429` and a `Retry-After` header. Reading comments and moderator replies do not use this quota. Set `rate_limit: 0` to disable the limiter. The public form also supports CSRF, a honeypot and a submission validation event for the application's CAPTCHA integration.

## Updating an existing installation

Remove `page_size`, `max_page_size` and `root_order` from existing bundle configuration. Pass `limit`, `page` and `order` as list query parameters.

The new model stores real relations in `subject` and `parentComment`. It separates `moderationStatus` from the OpenDXP publication flag and uses author fields instead of the old `username` and `email`.

For a previous InSquare installation, back up the database and class definitions and run the upgrade in a maintenance window before accepting new comments:

```sh
bin/console insquare:comments:upgrade pl
```

Replace `pl` with an enabled locale that matches legacy comments, which had no stored locale. The command also synchronizes the native moderation field and default admin translations for an already-current class definition. Refresh installed assets after upgrading with `bin/console assets:install public`. The conversion is specific to the previous InSquare schema. A project with its own `Comment` definition needs a project-specific migration. Keep one owner of the `Comment` class.

## Public API

Send `Accept: application/json` for JSON, or use the HTML response as a Twig fragment. Public payloads omit email addresses and account IDs.

| Route | Use |
|---|---|
| `insquare_opendxp_comments_widget` | `GET /comments/widget/{objectId}` renders the main form and the first page. Embed the route in a Twig master view with `render(path(...))`. |
| `insquare_opendxp_comments_list` | `GET /comments/{objectId}` with a required positive integer `limit`, `view=flat\|roots\|replies`, `parentId` for replies, and optional `page`, `order` and `locale`. |
| `insquare_opendxp_comments_submit` | Submit the rendered Symfony form to its POST action, including its CSRF token. |
| `insquare_opendxp_comments_focus` | Open a public comment by ID, including a comment outside the first page. JSON includes the path of ancestor IDs. |

For example, `GET /comments/42?view=roots&limit=12&page=2&order=asc` requests up to 12 root comments from the second page, oldest first. The list honors the requested size and returns HTTP `400` if `limit` is missing or pagination parameters are invalid. If omitted, `page` is `1` and `order` is `desc` for roots or flat lists and `asc` for replies. The bundled widget and focus view use a preview of 20 items when no `limit` is supplied and accept overrides in the request.

The requested `limit` bounds the database result. Large limits can produce large JSON or HTML responses, so the integrating application chooses a size appropriate to its use case.

The base widget and form work as ordinary HTML. A project can enhance the form and list navigation with AJAX. The bundle has no configured thread depth limit. The database must allow enough recursive CTE iterations for the expected depth (`max_recursive_iterations` in MariaDB or `cte_max_recursion_depth` in MySQL). A hidden ancestor hides its descendants from all public views, including the flat list and focus endpoint. When discussions are language-specific, replies belong to the language of the root discussion.

A project can implement `Subject\CommentSubjectAdapterInterface` for language-specific availability and public links. Generate object URLs with the OpenDXP class link generator or an adapter based on it. Bind `Controller\Frontend\CommentAuthorProviderInterface` to resolve logged-in application users from the request. A project can handle `Form\CommentSubmissionEvent` to validate CAPTCHA. Guest authors enter a name and email and, by default, subscribe to replies unless they clear the checkbox.

## Moderation and email

Open **Comments** in the OpenDXP admin menu. It opens the configured data object folder with the standard OpenDXP search and grid. Open a comment as an object, edit **Moderation Status** and save. **Approved** publishes it. **Pending** and **Rejected** remove it from public view, including its replies. A moderator can also unpublish an approved comment with OpenDXP's native action.

Use **Reply** in the object toolbar to publish an administrator reply immediately. The parent must be public, or the configured automatic approval must be able to publish it. The project keeps the existing bundle permissions and OpenDXP object permissions. Comments without replies can be deleted individually through OpenDXP.

For a non-admin role, grant the OpenDXP `objects` permission, access to the comments folder and the relevant object workspace permissions. Assign `insquare_comments_view` to open the folder and view comments, `insquare_comments_moderate` to edit and change publication, `insquare_comments_reply` to publish replies, and `insquare_comments_delete` to delete comments. Configure mail delivery and the application's Symfony secret through the host environment. The secret signs unsubscribe links.

| WebsiteSetting | Value |
|---|---|
| `comments_pending_email_document` | Email document for a new comment or reply requiring moderation. Set the moderator addresses in this document's **To** field. |
| `comments_publish_email_document` | Email document for notifying an author about publication. The author is the recipient. |
| `comments_reply_email_document` | Email document for notifying a subscribed author about a direct reply. The subscriber is the recipient. |

Select an Email document for each setting of type **Document**. The settings store document IDs so renaming or moving an Email document preserves the reference.

Before upgrading an existing installation, set the moderation recipients in the pending Email document's **To** field. The upgrade command converts text paths pointing to Email documents into document references. If an old path cannot be resolved, select the document in Website Settings after upgrading. A populated `comments_admin_emails` setting remains available for reference until all recipients in the pending Email document's **To** field are valid and at least one recipient is present. Rerun the upgrade command after configuring **To** to remove the old setting.

Email documents receive `commentId`, `authorName`, `content` and `locale`. Pending mail also receives `adminPath`. Public mail receives `commentUrl`, and reply mail additionally receives `unsubscribeUrl`. Include the unsubscribe link in reply templates. Configure Symfony's router default URI for absolute links when email is generated by a worker.

By default, Messenger handles the bundle's message on the default bus. To enqueue notification processing, route `InSquare\OpendxpCommentsBundle\Message\CommentNotification` to a transport and run its consumer. Existing Symfony mailer routing applies separately. Missing email documents disable the corresponding notifications.

Native moderation triggers first-publication notifications for approved comments and any approved replies that become visible at the same time. The public API rechecks the subject's current availability on each request.

## Development checks

Run these commands from the standalone bundle directory. The smoke test checks bundle configuration and routing without a host application or database.

```sh
composer install --no-plugins --no-scripts
php tests/smoke.php
```

GitHub Actions runs the smoke test together with PHP and JavaScript syntax checks.
