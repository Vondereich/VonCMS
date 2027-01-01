# Cloudflare R2 image storage (Experimental)

> **Experimental in v1.29.1.** This feature has been tested with a simulated R2 server, not yet with a live Cloudflare account. Try it with a separate test bucket first, and keep the copies on your server. Please report results in [GitHub Issues](https://github.com/Vondereich/VonCMS/issues).

R2 is optional and off by default. When it is on, new images are also stored in your own Cloudflare R2 bucket and visitors load them from there. Images that are not in R2 keep working from your server.

## Set up

1. In Cloudflare, create an R2 bucket. Cloudflare asks you to add an R2 subscription first; see [R2 pricing](https://developers.cloudflare.com/r2/pricing/) for the free allowance and current prices.
2. Connect a custom domain to the bucket, such as `media.example.com`. The domain must be in the same Cloudflare account. Cloudflare limits `r2.dev` addresses and does not cache them, so use one for testing only.
3. Create an R2 API token with **Object Read & Write** access to this bucket only.
4. After upgrading from an older version, run **Database Repair** in VonCMS.
5. Sign in as the Primary Admin and open **Settings > Media > Storage**. Choose **Cloudflare R2** under **Image storage**, then fill in the Account ID, bucket name, public image address and both keys. If the bucket was created with EU jurisdiction, tick that option.
6. Select **Test and turn on R2**. VonCMS stores a small test image, opens it at the public address and removes it. If a step fails, the message says which one.

Keys are stored encrypted. Leave their fields empty to keep the saved keys.

## What goes to R2

- JPEG, PNG, GIF, WebP and ICO images from the media uploader, with their smaller sizes. File names may contain English letters, numbers, `-` and `_`; VonCMS already gives new uploads such names.
- Site logos and icons, SVG and AVIF files and other uploads stay on your server.
- If R2 does not answer within about 20 seconds, the upload still succeeds. The image stays on your server and can be sent later.

## Older images

**Send images** copies library images to R2 in small batches. You can stop and continue later; nothing is sent twice. The copy on your server stays, and existing posts keep their current image addresses. Images that you insert from the library afterwards use R2.

**Check images in R2** reports files that are missing. It changes nothing by itself. **Send missing images again** restores them from the copy on your server, where there is one.

## Free disk space on your server

**Remove new images from this server after R2 has them** applies to new uploads only. R2 then holds the only copy, so keep your own backup of the bucket.

VonCMS allows this option only when your web server passes missing images to VonCMS:

- **Apache and LiteSpeed:** run **System Tools > Repair `.htaccess`** once.
- **Nginx:** use the uploaded-image block in the [VPS guide](VPS.md).

## Turning R2 off or changing it

Turning R2 off affects new uploads only; images already in R2 still load from there. While images are in R2, the account, bucket and image address cannot be changed. New keys can be saved at any time.

To take the account details and both keys off your site, turn R2 off and select **Remove saved details**. The button appears once your site has no image left in R2. Files of uploads that did not finish may stay in the bucket; you can delete them in Cloudflare. Delete the API token in Cloudflare as well if nothing else uses it.

## Deleting

Deleting an image in the Media Library removes it from R2 and from your server. If R2 does not answer, nothing is deleted on your server and you can try again. A visitor's browser or a Cloudflare cache may show a deleted image until its cached copy expires; purge it in Cloudflare if it must disappear at once.

## Backups, moves and copies

A database backup contains the list of images in R2, not the images themselves.

After a restore, or when the site runs at another address or in another folder, images in R2 still show, but VonCMS sends and deletes nothing until you confirm the site in **Settings > Media > Storage**:

- **This is the same site** continues with the same images in R2.
- **This is a copy** is for test and staging sites. The copy stores its images separately and never deletes images of the original site.

A copy that uses the same address and the same folder path as the original, for example on another server behind a changed `hosts` file, cannot be recognized. Turn R2 off or use other keys there.

If the private key file on the server is lost, the saved R2 keys cannot be read. Enter both keys again; the images are not affected.
