# Youth liveness selfie setup

Phase 1 uses **AWS Rekognition Face Liveness** through the AWS Amplify web
`FaceLivenessDetector`. It verifies liveness and stores only the service's reference
image. It does not scan government IDs, compare a face with an ID, or expose a
public photo gallery.

## Database and private storage

1. Apply `database/postgres/migrations/020_youth_profile_liveness_photo.sql` to
   the Supabase PostgreSQL database.
2. Create a Supabase Storage bucket named `avatars` (or set
   `SUPABASE_AVATARS_BUCKET` to another bucket name).
3. Keep the bucket **private**. Do not add a public policy or public ACL.
   The PHP API uses the server-only `SUPABASE_SERVICE_ROLE_KEY` to upload,
   delete, and create short-lived signed URLs.

The migration adds `avatar_path`, `photo_status` (`none`, `pending`, `verified`,
or `failed`), `photo_verified_at`, and `photo_liveness_session_id` to
`youth_profiles`, and creates the per-user attempt-rate table.

## AWS configuration

Create an AWS account and configure Face Liveness in a supported AWS Region. The
backend must have an IAM identity with `rekognition:CreateFaceLivenessSession`
and `rekognition:GetFaceLivenessSessionResults`. Set these server environment
variables (never add AWS secrets to browser code):

```text
AWS_REKOGNITION_REGION=us-east-1
AWS_ACCESS_KEY_ID=<server IAM access key>
AWS_SECRET_ACCESS_KEY=<server IAM secret>
AWS_SESSION_TOKEN=<optional temporary-session token>
AWS_COGNITO_IDENTITY_POOL_ID=<region>:<identity-pool-uuid>
AWS_FACE_LIVENESS_MIN_CONFIDENCE=80
```

The Cognito identity pool must allow unauthenticated/guest identities. Its
unauthenticated IAM role should allow only
`rekognition:StartFaceLivenessSession` on `*`; it must not receive permissions
to create or retrieve sessions. The Cognito identity pool ID and AWS region are
client configuration and are returned by the authenticated session endpoint.
No AWS secret or Supabase service-role key is sent to the browser.

The default minimum confidence threshold is 80/100 to reduce false rejections
while still requiring AWS Face Liveness to return a successful server-verified
result. Lowering the threshold can increase false acceptance, so test it with
the deployment's supported devices and monitor false-accept/false-reject rates
before production. Do not replace this check with face detection or blinking
alone; those do not provide equivalent liveness protection. On Render, update
`AWS_FACE_LIVENESS_MIN_CONFIDENCE` to `80` (or remove the override to use the
default) and redeploy/restart the service. Liveness is probabilistic and is not
an identity document check.

## Browser bundle

`assets/js/photo-liveness.jsx` wraps the official Amplify React liveness detector
for the existing static HTML page. The generated `assets/js/photo-liveness.bundle.js`
and `.css` are served by the site. Rebuild them after changing the source:

```text
npm ci
npm run build:photo-liveness
```

Serve the page over HTTPS (localhost is allowed for development) so camera
access works. The visitor must allow camera access and accept the photo-specific
consent before a session can be created.

## Flow and security checks

- Youth activation Steps 1–2 and SMS OTP remain unchanged. After login,
  `api/me.php` reports `photo_status`; the youth page guard redirects any
  unverified youth to `photo-onboarding.html`.
- Both state-changing liveness endpoints require a youth session and CSRF token.
  Session creation is limited to five attempts per youth per hour.
- The browser streams the liveness capture to AWS using Cognito guest credentials.
  `complete_liveness.php` independently calls AWS `GetFaceLivenessSessionResults`,
  checks the AWS status and configured confidence threshold, validates the
  reference image with `finfo` and image parsing, and only then uploads it.
- Avatar keys use `youth/{user_id}/{random}.jpg` or `.webp`; the image MIME type
  is verified and uploads are limited to 5 MB. No image bytes are written to logs.
- `api/photo/get_avatar.php` requires the youth's own session or an admin/SK
  official session, then redirects to a 10-minute signed URL.

## QA checklist

1. **Liveness fail:** use a failed/low-confidence session. Verify no object is
   uploaded to `avatars`, `photo_status` becomes `failed`, and a friendly retry
   message is shown.
2. **Liveness pass:** complete a successful live check above the configured
   threshold. Verify a `youth/{user_id}/...jpg` (or `.webp`) object appears in
   the private `avatars` bucket, `avatar_path` contains only the object key,
   `photo_status` is `verified`, and `photo_verified_at` is set.
3. **Photo display:** verify the photo appears on the profile page and Digital
   Youth ID. Verify initials/placeholders remain when no verified avatar exists.
   Verify the admin youth-registry table and details modal show the avatar.
4. **Avatar authorization:** unauthenticated `GET api/photo/get_avatar.php`
   returns 401; one youth cannot request another member's photo; an admin can
   request a member photo. Authenticated requests redirect to a valid signed
   URL that works and expires after 10 minutes.
5. **Session and CSRF:** missing/invalid CSRF is rejected by both POST APIs;
   the sixth session request within one hour is rate-limited.
6. **Activation regression:** complete masterlist verification, mobile SMS OTP,
   and account activation (Steps 1–2); sign in with the new account and confirm
   onboarding appears until the photo is verified.
