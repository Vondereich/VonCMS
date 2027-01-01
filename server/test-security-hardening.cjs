// Focused PHP + real DOM/React checks. Browser dependencies may be supplied externally.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { spawnSync } = require('node:child_process');
const ts = require('typescript');
const React = require('react');
const { renderToStaticMarkup } = require('react-dom/server');
const root = path.resolve(__dirname, '..');
const php = process.argv[2] || 'php';
const phpResult = spawnSync(php, [path.join(__dirname, 'integration/security-hardening.php')], {
  encoding: 'utf8',
});
if (phpResult.status !== 0) throw new Error(phpResult.stderr || phpResult.stdout);
console.log(phpResult.stdout.trim());

// Actual multipart uploads through PHP CGI, with isolated auth/DB stubs and real GD/filesystem.
function uploadChecks() {
  const os = require('node:os');
  const resolvedPhp = spawnSync(php, ['-r', 'echo PHP_BINARY;'], { encoding: 'utf8' });
  assert.equal(resolvedPhp.status, 0, resolvedPhp.stderr);
  const cgi = path.join(
    path.dirname(resolvedPhp.stdout.trim()),
    process.platform === 'win32' ? 'php-cgi.exe' : 'php-cgi'
  );
  if (!fs.existsSync(cgi)) {
    console.log('WARN Media multipart/runtime-path checks NOT_RUN: PHP CGI is unavailable.');
    return;
  }
  const fixture = fs.mkdtempSync(path.join(os.tmpdir(), 'von-media-upload-'));
  try {
    const site = path.join(fixture, 'site');
    const api = path.join(site, 'api');
    fs.mkdirSync(api, { recursive: true });
    fs.mkdirSync(path.join(site, 'data'));
    fs.mkdirSync(path.join(fixture, 'php-tmp'));
    for (const file of ['upload_file.php', 'ImageProcessor.php'])
      fs.copyFileSync(path.join(root, 'public/api', file), path.join(api, file));
    fs.mkdirSync(path.join(api, 'media'));
    fs.copyFileSync(
      path.join(root, 'public/api/media/LocationMetadata.php'),
      path.join(api, 'media/LocationMetadata.php')
    );
    fs.copyFileSync(
      path.join(root, 'public/api/media/SvgLogo.php'),
      path.join(api, 'media/SvgLogo.php')
    );
    fs.mkdirSync(path.join(site, 'core'));
    fs.copyFileSync(
      path.join(root, 'public/core/DataBoundary.php'),
      path.join(site, 'core/DataBoundary.php')
    );
    fs.copyFileSync(
      path.join(root, 'public/core/SettingsStorage.php'),
      path.join(site, 'core/SettingsStorage.php')
    );
    fs.copyFileSync(
      path.join(root, 'public/core/CredentialStore.php'),
      path.join(site, 'core/CredentialStore.php')
    );
    fs.cpSync(path.join(root, 'public/core/media-storage'), path.join(site, 'core/media-storage'), {
      recursive: true,
    });
    fs.copyFileSync(
      path.join(root, 'public/api/ai_provider_helper.php'),
      path.join(api, 'ai_provider_helper.php')
    );
    fs.copyFileSync(
      path.join(root, 'public/media_variants.php'),
      path.join(site, 'media_variants.php')
    );
    fs.writeFileSync(
      path.join(site, 'security.php'),
      `<?php
define('VONCMS_CORE_LOADED',true);
require_once __DIR__.'/core/DataBoundary.php';
class ResponseHelper {
  static function sendError($error, $status=500) { http_response_code($status); echo json_encode(['success'=>false,'error'=>$error instanceof Throwable?'QA database failed':$error]); exit; }
  static function scrubUrl($url) { return $url; }
}
class SessionManager {
  static function requireValidSession() {}
  static function requireAdmin() {if(!in_array(strtolower(getenv('QA_UPLOAD_ROLE')?:'admin'),['admin','root'],true))ResponseHelper::sendError('Admin access required',403);}
}
class CSRFProtection { static function requireToken() {} }
function sendApiHeaders($methods) { header('Content-Type: application/json'); }
function voncms_apply_site_timezone($pdo) {}
$_SESSION=['user'=>['id'=>1,'role'=>'admin']];
`
    );
    fs.writeFileSync(
      path.join(api, 'role_capability_helper.php'),
      '<?php function voncms_role_has_capability($role,$cap) { return true; }'
    );
    fs.writeFileSync(
      path.join(site, 'von_config.php'),
      `<?php
class QaStatement {
  function rowCount() { return 1; }
  function execute($values) {
    if (getenv('QA_DB_FAIL')) throw new RuntimeException('QA insert failure');
    file_put_contents(__DIR__.'/data/last-row.json',json_encode($values));
    return true;
  }
}
class QaDatabase {
  function query($sql) { return new QaStatement; }
  function prepare($sql) { return new QaStatement; }
  function lastInsertId() { return '17'; }
}
$pdo=new QaDatabase;
if (getenv('QA_DB_MEDIA')) {
  class QaMediaPreferencesStatement extends PDOStatement {
    public function rowCount():int {return str_contains($this->queryString,'sqlite_master')?count($this->fetchAll()):parent::rowCount();}
  }
  class QaMediaPreferencesPDO extends PDO {
    public function query(string $sql, ?int $mode=null, mixed ...$args): PDOStatement|false {
      if ($sql==="SHOW TABLES LIKE 'media'") $sql="SELECT name FROM sqlite_master WHERE name='media'";
      return parent::query($sql,$mode,...$args);
    }
  }
  $pdo=new QaMediaPreferencesPDO('sqlite::memory:',null,null,[PDO::ATTR_STATEMENT_CLASS=>[QaMediaPreferencesStatement::class]]);
  $pdo->exec('CREATE TABLE media(filename TEXT,filepath TEXT,filetype TEXT,filesize INT,uploaded_by INT,alt_text TEXT,caption TEXT,uploaded_at TEXT,created_at TEXT)');
  $pdo->exec('CREATE TABLE settings(setting_group TEXT,setting_key TEXT,setting_value TEXT,setting_type TEXT)');
  foreach(json_decode(getenv('QA_DB_MEDIA'),true) as $key=>$value) {
    $pdo->prepare('INSERT INTO settings VALUES(?,?,?,?)')->execute(['media',$key,json_encode($value),'json']);
  }
}
`
    );
    const image = path.join(fixture, 'sample.png');
    const generated = spawnSync(
      php,
      ['-r', '$im=imagecreatetruecolor(1000,500); imagepng($im,$argv[1]);', image],
      { encoding: 'utf8' }
    );
    assert.equal(generated.status, 0, generated.stderr);
    const png = fs.readFileSync(image);
    const settingsPath = path.join(site, 'data/site_settings.json');
    let cases = 0;
    function upload(
      settings,
      scriptName,
      fields = {},
      failure = false,
      filename = 'test.png',
      bytes = png,
      expectedSuccess,
      fileField = 'file',
      role = 'admin',
      databaseMedia = null,
      disableGd = false
    ) {
      if (settings === null) fs.rmSync(settingsPath, { force: true });
      else fs.writeFileSync(settingsPath, JSON.stringify(settings));
      const boundary = 'VonCMSMediaFixtureBoundary';
      const body = Buffer.concat([
        ...Object.entries(fields).map(([name, value]) =>
          Buffer.from(
            `--${boundary}\r\nContent-Disposition: form-data; name="${name}"\r\n\r\n${value}\r\n`
          )
        ),
        Buffer.from(
          `--${boundary}\r\nContent-Disposition: form-data; name="${fileField}"; filename="${filename}"\r\nContent-Type: image/png\r\n\r\n`
        ),
        bytes,
        Buffer.from(`\r\n--${boundary}--\r\n`),
      ]);
      const run = spawnSync(
        cgi,
        [
          '-d',
          'display_errors=0',
          // Failure injection replaces the copied processor; CGI must read its current contents.
          '-d',
          'opcache.enable=0',
          '-d',
          disableGd ? 'disable_functions=imagecreatetruecolor' : 'disable_functions=',
          '-d',
          `upload_tmp_dir=${path.join(fixture, 'php-tmp')}`,
        ],
        {
          cwd: fixture,
          input: body,
          encoding: 'utf8',
          env: {
            ...process.env,
            REDIRECT_STATUS: '1',
            REQUEST_METHOD: 'POST',
            CONTENT_TYPE: `multipart/form-data; boundary=${boundary}`,
            CONTENT_LENGTH: String(body.length),
            SCRIPT_FILENAME: path.join(api, 'upload_file.php'),
            SCRIPT_NAME: scriptName,
            SERVER_PROTOCOL: 'HTTP/1.1',
            QA_DB_FAIL: failure ? '1' : '',
            QA_UPLOAD_ROLE: role,
            QA_DB_MEDIA: databaseMedia === null ? '' : JSON.stringify(databaseMedia),
          },
        }
      );
      assert.equal(run.status, 0, run.stderr);
      const split = run.stdout.search(/\r?\n\r?\n/);
      assert.ok(split >= 0, run.stdout);
      const payload = JSON.parse(run.stdout.slice(split).trim());
      assert.equal(
        payload.success,
        expectedSuccess ?? (!failure && bytes === png && /\.png$/i.test(filename)),
        JSON.stringify(payload)
      );
      assert.equal(
        fs.readdirSync(path.join(fixture, 'php-tmp')).length,
        0,
        'PHP upload temp file leaked'
      );
      cases++;
      return payload;
    }
    const flat = {
      media: {
        storage: { folderStructure: 'flat' },
        optimization: { enabled: true, convertToWebP: true },
      },
    };
    for (const base of ['', '/zangetsu']) {
      for (const [databaseEnabled, mirrorEnabled] of [
        [false, null],
        [false, true],
        [true, false],
        [false, false],
        [null, true],
      ]) {
        const snapshot =
          mirrorEnabled === null
            ? null
            : {
                media: {
                  storage: { folderStructure: 'flat' },
                  optimization: { enabled: mirrorEnabled },
                },
              };
        const uploaded = upload(
          snapshot,
          base + '/api/upload_file.php',
          {},
          false,
          'prefs.png',
          png,
          true,
          'file',
          'admin',
          {
            storage: { folderStructure: 'flat' },
            ...(databaseEnabled === null ? {} : { optimization: { enabled: databaseEnabled } }),
          }
        );
        assert.equal(
          uploaded.processed !== null,
          databaseEnabled === true,
          'Upload ignored the committed DB media preference'
        );
      }
    }
    for (const base of ['', '/zangetsu']) {
      for (const fields of [
        {},
        { context: 'system', systemImageType: 'logo' },
        { folderStructure: 'flat' },
      ]) {
        const result = upload(flat, base + '/api/upload_file.php', fields);
        assert.ok(
          !result.path.includes('/'),
          'omitted editor/system folder must honor configured Flat'
        );
        assert.equal(result.url, base + '/uploads/' + result.filename);
        const stored = path.join(site, 'uploads', result.path);
        assert.ok(fs.existsSync(stored));
        assert.equal(
          JSON.parse(fs.readFileSync(path.join(site, 'data/last-row.json'))).filepath,
          'uploads/' + result.path
        );
        if (fields.context === 'system') {
          assert.equal(result.extension, 'png');
          assert.equal(result.imageSrcSet, null);
        } else {
          assert.equal(result.extension, 'webp');
          assert.ok(result.imageSrcSet.includes('_480w.webp'));
          assert.ok(
            !fs.existsSync(stored.replace(/\.webp$/, '.png')),
            'converted original must not be duplicated'
          );
        }
      }
      for (const [settings, fields] of [
        [{}, {}],
        [flat, { folderStructure: 'year_month' }],
      ]) {
        const result = upload(settings, base + '/api/upload_file.php', fields);
        assert.match(result.path, /^\d{4}\/\d{2}\/[^/]+$/);
        assert.equal(result.url, base + '/uploads/' + result.path);
        assert.ok(fs.existsSync(path.join(site, 'uploads', result.path)));
      }
    }
    for (const filename of [
      'gambar café 中文 😀.png',
      'foto & #100% (final).png',
      '../../outside.png',
      '..\\outside.png',
      'image.php.png',
      'UPPER.PNG',
    ]) {
      const result = upload(flat, '/zangetsu/api/upload_file.php', {}, false, filename);
      assert.match(result.filename, /^[A-Za-z0-9_-]+\.webp$/);
      assert.equal(result.path, result.filename);
      assert.equal(result.url, '/zangetsu/uploads/' + result.filename);
      assert.ok(fs.existsSync(path.join(site, 'uploads', result.filename)));
    }
    for (const media of [
      'invalid',
      { storage: 'invalid', optimization: 'invalid' },
      {
        storage: { cdnUrl: [] },
        optimization: { maxWidth: [], quality: [], compressionLevel: [] },
      },
    ]) {
      const result = upload({ media }, '/api/upload_file.php');
      assert.match(result.path, /^\d{4}\/\d{2}\/[^/]+$/);
      assert.ok(
        fs.existsSync(path.join(site, 'uploads', result.path)),
        'Malformed old media settings blocked a valid upload.'
      );
    }
    // Variants run here against the copied app's registry, never the source checkout's data/.
    for (const [width, height] of [
      [1, 4000],
      [4000, 1],
      [1200, 1],
      [1200, 80],
    ]) {
      const thin = spawnSync(
        php,
        [
          '-r',
          '$im=imagecreatetruecolor((int)$argv[1],(int)$argv[2]); imagepng($im);',
          String(width),
          String(height),
        ],
        { encoding: null }
      );
      assert.equal(thin.status, 0, thin.stderr.toString());
      const result = upload(flat, '/api/upload_file.php', {}, false, 'thin.png', thin.stdout, true);
      assert.ok(fs.existsSync(path.join(site, 'uploads', result.path)));
      assert.equal(result.extension, 'webp');
      assert.equal(
        JSON.parse(fs.readFileSync(path.join(site, 'data/last-row.json'))).filepath,
        'uploads/' + result.path
      );
      const ratio = Math.min(1, 1920 / width, 1080 / height);
      const outputWidth = Math.max(1, Math.round(width * ratio));
      const outputHeight = Math.max(1, Math.round(height * ratio));
      const widths = [480, 768, 960].filter((candidate) => candidate < outputWidth);
      const stored = path.join(site, 'uploads', result.path);
      const variantPaths = widths.map((candidate) =>
        stored.replace(/\.webp$/, '_' + candidate + 'w.webp')
      );
      const sizes = spawnSync(
        php,
        [
          '-r',
          'echo json_encode(array_map("getimagesize",array_slice($argv,1)));',
          stored,
          ...variantPaths,
        ],
        { encoding: 'utf8' }
      );
      assert.equal(sizes.status, 0, sizes.stderr);
      const dimensions = JSON.parse(sizes.stdout).map((size) => [size[0], size[1]]);
      assert.deepEqual(dimensions, [
        [outputWidth, outputHeight],
        ...widths.map((candidate) => [
          candidate,
          Math.max(1, Math.round((outputHeight * candidate) / outputWidth)),
        ]),
      ]);
    }
    require('./integration/media/svg-upload.cjs')({ upload, flat, site, api, png, root });
    const before = fs.readdirSync(path.join(site, 'uploads'), { recursive: true }).sort();
    const malformed = upload(
      flat,
      '/api/upload_file.php',
      {},
      false,
      'array.png',
      png,
      false,
      'file[]'
    );
    assert.equal(malformed.error, 'Invalid image upload data.');
    upload(flat, '/api/upload_file.php', {}, true);
    upload(
      flat,
      '/api/upload_file.php',
      {},
      false,
      'fake.png',
      Buffer.from('<?php echo "not an image";')
    );
    upload(flat, '/api/upload_file.php', {}, false, 'image.png.php');
    // Construct a GPS-bearing JPEG with a large SOF header: no huge pixel buffer is allocated.
    const gps = spawnSync(
      php,
      [
        '-r',
        `
$image=imagecreatetruecolor(1,1);ob_start();imagejpeg($image);$jpeg=ob_get_clean();
$tiff="II".pack('vV',42,8).pack('v',1).pack('vvVV',0x8825,4,1,26).pack('V',0);
$tiff.=pack('v',4).pack('vvV',1,2,2)."N\\0\\0\\0".pack('vvVV',2,5,3,80).pack('vvV',3,2,2)."E\\0\\0\\0".pack('vvVV',4,5,3,104).pack('V',0).pack('V*',3,1,8,1,0,1,101,1,41,1,0,1);
$exif="Exif\\0\\0".$tiff;$jpeg=substr($jpeg,0,2)."\\xff\\xe1".pack('n',strlen($exif)+2).$exif.substr($jpeg,2);
$sof=strpos($jpeg,"\\xff\\xc0");echo base64_encode(substr_replace($jpeg,pack('nn',8000,8000),$sof+5,4));
`,
      ],
      { encoding: 'utf8' }
    );
    assert.equal(gps.status, 0, gps.stderr);
    const smallGps = Buffer.from(gps.stdout, 'base64');
    const smallSof = smallGps.indexOf(Buffer.from([0xff, 0xc0]));
    assert.ok(smallSof > 0);
    smallGps.writeUInt16BE(1, smallSof + 5);
    smallGps.writeUInt16BE(1, smallSof + 7);
    const ordinaryJpeg = spawnSync(php, ['-r', '$im=imagecreatetruecolor(2,1);imagejpeg($im);'], {
      encoding: null,
    });
    assert.equal(ordinaryJpeg.status, 0);
    const orientation = Buffer.from(
      '45786966000049492a0008000000010012010300010000000600000000000000',
      'hex'
    );
    const app1 = Buffer.alloc(4);
    app1[0] = 0xff;
    app1[1] = 0xe1;
    app1.writeUInt16BE(orientation.length + 2, 2);
    const orientedJpeg = Buffer.concat([
      ordinaryJpeg.stdout.subarray(0, 2),
      app1,
      orientation,
      ordinaryJpeg.stdout.subarray(2),
    ]);
    const noExifPath = path.join(fixture, 'no-exif-orientation.jpg');
    fs.writeFileSync(noExifPath, orientedJpeg);
    const noExifResult = spawnSync(
      php,
      [
        '-d',
        'disable_functions=exif_read_data',
        '-r',
        'require $argv[1]; echo json_encode((new ImageProcessor(["generateResponsiveVariants"=>false]))->processUpload($argv[2]));',
        path.join(root, 'public/api/ImageProcessor.php'),
        noExifPath,
      ],
      { encoding: 'utf8' }
    );
    assert.equal(noExifResult.status, 0, noExifResult.stderr);
    assert.equal(
      JSON.parse(noExifResult.stdout).success,
      true,
      'Valid oriented JPEG was refused without EXIF extension'
    );
    assert.deepEqual(
      fs.readFileSync(noExifPath),
      orientedJpeg,
      'No-EXIF fallback lost orientation or compressed pixels'
    );
    const singleGif = Buffer.from('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==', 'base64');
    const metadataFormats = spawnSync(
      php,
      [
        '-r',
        `
$tiff=base64_decode($argv[1]);$im=imagecreatetruecolor(1,1);ob_start();imagepng($im);$png=ob_get_clean();
$xmp='<x:xmpmeta xmlns:x="adobe:ns:meta/" xmlns:exif="http://ns.adobe.com/exif/1.0/" exif:GPSLatitude="3,8N" exif:GPSLongitude="101,41E"/>';
$chunk=static fn($type,$data)=>pack('N',strlen($data)).$type.$data.pack('N',crc32($type.$data));
$gpsPng=substr($png,0,33).$chunk('eXIf',$tiff).$chunk('iTXt',"XML:com.adobe.xmp\\0\\0\\0\\0\\0".$xmp).substr($png,33);
$profile=static fn($bytes)=>chr(10).'exif'.chr(10).sprintf('%8d',strlen($bytes)).chr(10).chunk_split(bin2hex($bytes),72,chr(10));
$raw=$profile("Exif\\0\\0".$tiff);
$withText=static fn($type,$data)=>substr($png,0,33).$chunk($type,$data).substr($png,33);
$rawPng=$withText('tEXt',"Raw profile type exif\\0".$raw);
$zRawPng=$withText('zTXt',"Raw profile type exif\\0\\0".gzcompress($raw));
$app1Png=$withText('tEXt',"Raw profile type APP1\\0".$raw);
$app1XmpPng=$withText('tEXt',"Raw profile type APP1\\0".$profile("http://ns.adobe.com/xap/1.0/\\0".$xmp));
$rawOrientedPng=$withText('tEXt',"Raw profile type exif\\0".$profile(base64_decode($argv[2])));
$badRawPng=$withText('tEXt',"Raw profile type exif\\0".chr(10).'exif'.chr(10).'100'.chr(10).'1234');
$hugeRawPng=$withText('zTXt',"Raw profile type exif\\0\\0".gzcompress(str_repeat('X',3000000)));
ob_start();imagewebp($im);$webp=ob_get_clean();$chunk=static fn($type,$data)=>$type.pack('V',strlen($data)).$data.(strlen($data)%2?"\\0":'');
$payload='WEBP'.$chunk('VP8X',"\\x0c".str_repeat("\\0",9)).substr($webp,12).$chunk('EXIF',$tiff).$chunk('XMP ',$xmp);
echo json_encode(array_map('base64_encode',['png'=>$png,'gpsPng'=>$gpsPng,'webp'=>$webp,'gpsWebp'=>'RIFF'.pack('V',strlen($payload)).$payload,'rawPng'=>$rawPng,'zRawPng'=>$zRawPng,'app1Png'=>$app1Png,'app1XmpPng'=>$app1XmpPng,'rawOrientedPng'=>$rawOrientedPng,'badRawPng'=>$badRawPng,'hugeRawPng'=>$hugeRawPng]));
`,
        smallGps.subarray(12, 4 + smallGps.readUInt16BE(4)).toString('base64'),
        orientation.toString('base64'),
      ],
      { encoding: 'utf8' }
    );
    assert.equal(metadataFormats.status, 0, metadataFormats.stderr);
    const formatFixtures = JSON.parse(metadataFormats.stdout);
    const frame = singleGif.subarray(singleGif.indexOf(0x2c), -1);
    const animatedGif = Buffer.concat([
      singleGif.subarray(0, singleGif.indexOf(0x2c)),
      frame,
      frame,
      Buffer.from([0x3b]),
    ]);
    for (const base of ['', '/zangetsu']) {
      for (const [name, key] of [
        ['gps.png', 'gpsPng'],
        ['gps.webp', 'gpsWebp'],
        ['raw-gps.png', 'rawPng'],
        ['compressed-raw-gps.png', 'zRawPng'],
        ['app1-gps.png', 'app1Png'],
        ['app1-xmp-gps.png', 'app1XmpPng'],
      ]) {
        const bytes = Buffer.from(formatFixtures[key], 'base64');
        const cleaned = upload(null, base + '/api/upload_file.php', {}, false, name, bytes, true);
        const cleanedPath = path.join(site, 'uploads', cleaned.path);
        const stored = fs.readFileSync(cleanedPath);
        assert.equal(stored.includes(Buffer.from('GPSLatitude')), false);
        assert.equal(stored.includes(Buffer.from('GPSLongitude')), false);
        assert.equal(stored.includes(Buffer.from('Exif\0\0')), false);
        if (name.endsWith('.png'))
          assert.deepEqual(
            stored,
            Buffer.from(formatFixtures.png, 'base64'),
            'PNG pixel/container bytes changed beyond metadata'
          );
        const dimensions = spawnSync(
          php,
          ['-r', 'echo json_encode(getimagesize($argv[1]));', cleanedPath],
          { encoding: 'utf8' }
        );
        assert.equal(dimensions.status, 0);
        const size = JSON.parse(dimensions.stdout);
        assert.deepEqual([size[0], size[1]], [1, 1]);
        if (name.endsWith('.webp')) {
          assert.equal(stored.includes(Buffer.from('EXIF')), false);
          assert.equal(stored.includes(Buffer.from('XMP ')), false);
          assert.ok(
            stored.includes(Buffer.from(formatFixtures.webp, 'base64').subarray(12)),
            'WebP compressed pixels changed'
          );
        }
        fs.unlinkSync(cleanedPath);
      }
      const orientedPng = upload(
        null,
        base + '/api/upload_file.php',
        {},
        false,
        'raw-oriented.png',
        Buffer.from(formatFixtures.rawOrientedPng, 'base64'),
        true
      );
      const orientedPngPath = path.join(site, 'uploads', orientedPng.path);
      const pngBytes = fs.readFileSync(orientedPngPath);
      assert.equal(pngBytes.includes(Buffer.from('Raw profile type exif')), false);
      assert.ok(
        pngBytes.includes(orientation.subarray(6)),
        'PNG raw EXIF cleanup lost orientation'
      );
      fs.unlinkSync(orientedPngPath);
      for (const key of ['badRawPng', 'hugeRawPng']) {
        const refused = upload(
          null,
          base + '/api/upload_file.php',
          {},
          false,
          key + '.png',
          Buffer.from(formatFixtures[key], 'base64'),
          false
        );
        assert.match(refused.error, /metadata.*cleaned safely/);
      }
      const sanitized = upload(
        null,
        base + '/api/upload_file.php',
        {},
        false,
        'fresh-gps.jpg',
        smallGps,
        true,
        'file',
        'admin',
        { storage: { folderStructure: 'flat' } }
      );
      const sanitizedPath = path.join(site, 'uploads', sanitized.path);
      assert.equal(fs.readFileSync(sanitizedPath).includes(Buffer.from('Exif\0\0')), false);
      fs.unlinkSync(sanitizedPath);
      const noGd = upload(
        flat,
        base + '/api/upload_file.php',
        {},
        false,
        'no-gd-gps.jpg',
        smallGps,
        true,
        'file',
        'admin',
        null,
        true
      );
      const noGdPath = path.join(site, 'uploads', noGd.path);
      assert.equal(fs.readFileSync(noGdPath).includes(Buffer.from('Exif\0\0')), false);
      fs.unlinkSync(noGdPath);
      for (const [name, bytes] of [
        ['oriented.jpg', orientedJpeg],
        ['animated.gif', animatedGif],
      ]) {
        const keep = upload(null, base + '/api/upload_file.php', {}, false, name, bytes, true);
        const keepPath = path.join(site, 'uploads', keep.path);
        assert.deepEqual(
          fs.readFileSync(keepPath),
          bytes,
          'As-is upload changed orientation or animation bytes'
        );
        fs.unlinkSync(keepPath);
      }
      const accepted = upload(
        flat,
        base + '/api/upload_file.php',
        {},
        false,
        'optimized-gps.jpg',
        smallGps,
        true
      );
      const stored = fs.readFileSync(path.join(site, 'uploads', accepted.path));
      assert.equal(
        stored.includes(Buffer.from('Exif\0\0')),
        false,
        'Optimization retained JPEG EXIF/GPS'
      );
      // Successful control belongs to this case, not the following failed-upload inventory.
      fs.unlinkSync(path.join(site, 'uploads', accepted.path));
    }
    for (const base of ['', '/zangetsu']) {
      const kept = upload(
        flat,
        base + '/api/upload_file.php',
        {},
        false,
        'gps-fallback.jpg',
        Buffer.from(gps.stdout, 'base64'),
        true
      );
      assert.equal(kept.processed.resized, false);
      assert.equal(kept.responsiveVariantStatus, 'fallback_original');
      assert.equal(
        fs.readFileSync(path.join(site, 'uploads', kept.path)).includes(Buffer.from('Exif\0\0')),
        false
      );
      fs.unlinkSync(path.join(site, 'uploads', kept.path));
    }
    // Force a processor exception after it has written the canonical WebP and a variant.
    // Only this disposable copied class is replaced; the actual endpoint/CGI path is unchanged.
    const processorPath = path.join(api, 'ImageProcessor.php');
    const realProcessor = fs.readFileSync(processorPath);
    const lastRow = fs.readFileSync(path.join(site, 'data/last-row.json'));
    try {
      fs.writeFileSync(
        processorPath,
        `<?php
class ImageProcessor {
  static function isGdAvailable() { return true; }
  function __construct($settings) {}
  function processUpload($path) {
    $webp=dirname($path).'/'.pathinfo($path,PATHINFO_FILENAME).'.webp';
    file_put_contents($webp,'qa incomplete conversion');
    $variant=voncms_build_responsive_variant_relative_path($webp,480);
    file_put_contents($variant,'qa incomplete variant');
    if (!voncms_record_generated_media_variants($webp,[$variant])) throw new RuntimeException('QA registry setup failed');
    file_put_contents(dirname(__DIR__).'/data/qa-variant-registered','yes');
    throw new ValueError('QA processor failure must not escape to the client');
  }
}
`
      );
      const failed = upload(flat, '/api/upload_file.php', {}, false, 'exception.png', png, false);
      assert.equal(failed.error, 'Image processing failed safely. Please try another image.');
      assert.equal(fs.readFileSync(path.join(site, 'data/qa-variant-registered'), 'utf8'), 'yes');
      assert.deepEqual(fs.readFileSync(path.join(site, 'data/last-row.json')), lastRow);
      const registry = spawnSync(
        php,
        [
          '-r',
          'require $argv[1]; echo json_encode(voncms_load_generated_media_variant_registry($argv[2]));',
          path.join(site, 'media_variants.php'),
          path.join(site, 'uploads'),
        ],
        { encoding: 'utf8' }
      );
      assert.equal(registry.status, 0, registry.stderr);
      assert.ok(
        !registry.stdout.includes('exception_'),
        'Failed upload left a variant registry entry'
      );
    } finally {
      fs.writeFileSync(processorPath, realProcessor);
    }
    assert.deepEqual(
      fs.readdirSync(path.join(site, 'uploads'), { recursive: true }).sort(),
      before,
      'failed uploads left image files or variants'
    );
    assert.ok(fs.existsSync(path.join(site, 'data/generated_media_variants.php')));
    assert.ok(!fs.readdirSync(path.join(site, 'data')).some((file) => file.includes('.tmp.')));
    // A local directory link must not make Sync index or Rebuild write outside uploads.
    const outside = path.join(fixture, 'outside');
    fs.mkdirSync(outside);
    fs.copyFileSync(image, path.join(outside, 'outside.png'));
    let linksAvailable = true;
    const directoryLink = (target, link) => {
      try {
        fs.symlinkSync(target, link, process.platform === 'win32' ? 'junction' : 'dir');
      } catch (error) {
        if (!['EPERM', 'EACCES', 'ENOSYS'].includes(error.code)) throw error;
        linksAvailable = false;
      }
    };
    directoryLink(outside, path.join(site, 'uploads/linked'));
    const registered = path.join(site, 'uploads/purge-linked');
    fs.mkdirSync(registered);
    fs.copyFileSync(image, path.join(registered, 'source.png'));
    fs.copyFileSync(image, path.join(registered, 'source_480w.png'));
    const record = spawnSync(
      php,
      [
        '-r',
        "require $argv[1]; if(!voncms_record_generated_media_variants($argv[2].'/purge-linked/source.png',[$argv[2].'/purge-linked/source_480w.png'],$argv[2])) exit(2);",
        path.join(site, 'media_variants.php'),
        path.join(site, 'uploads'),
      ],
      { encoding: 'utf8' }
    );
    assert.equal(record.status, 0, record.stderr);
    // A web server keeps the compiled record in OPcache. Images handled in quick succession must
    // still build on the newest record instead of replacing it.
    const cachedSite = path.join(fixture, 'cached-record');
    fs.mkdirSync(path.join(cachedSite, 'uploads'), { recursive: true });
    for (const name of ['a', 'b', 'c'])
      for (const file of [`${name}.png`, `${name}_480w.png`])
        fs.copyFileSync(image, path.join(cachedSite, 'uploads', file));
    const cachedCode = `require $argv[1]; $up=$argv[2].'/uploads'; $file=$argv[2].'/data/generated_media_variants.php';
if(!function_exists('opcache_get_status') || !@opcache_get_status(false)) { echo 'NO_OPCACHE'; exit; }
$add=fn($n)=>voncms_record_generated_media_variants("$up/$n.png",["$up/{$n}_480w.png"],$up);
$add('a'); touch($file,time()-3600); clearstatcache(); include $file;
if(!opcache_is_script_cached($file)) { echo 'NOT_CACHED'; exit; }
$add('b'); $add('c'); voncms_unregister_generated_media_variants_for_source("$up/a.png",$up);
$read=function() use($up) { unset($GLOBALS['voncms_generated_media_variant_registry_cache']); return voncms_load_generated_media_variant_registry($up); };
echo implode(',',array_keys($read()['sources'])),' ';
touch($file,time()-3600); clearstatcache(); $read();
$wasted=fn()=>opcache_get_status(false)['memory_usage']['wasted_memory']; $before=$wasted(); $read(); $read(); echo $wasted()-$before;`;
    const cachedArgs = [
      ...['-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-r', cachedCode],
      ...[path.join(site, 'media_variants.php'), cachedSite],
    ];
    let cachedRun = spawnSync(php, cachedArgs, { encoding: 'utf8' });
    if (cachedRun.stdout.includes('NO_OPCACHE'))
      cachedRun = spawnSync(php, ['-d', 'zend_extension=opcache', ...cachedArgs], {
        encoding: 'utf8',
      });
    if (cachedRun.stdout.includes('NO_OPCACHE'))
      console.log('WARN Image copy record with OPcache NOT_RUN: this PHP has no OPcache.');
    else {
      // The newest record is read back, and reading it leaves OPcache alone.
      assert.equal(cachedRun.stdout.trim(), 'b.png,c.png 0', cachedRun.stderr);
      console.log('PASS image copy record stays complete with OPcache.');
    }
    const moved = path.join(fixture, 'outside-registered');
    fs.renameSync(registered, moved);
    directoryLink(moved, registered);
    const changed = path.join(site, 'uploads/changed');
    fs.mkdirSync(changed);
    fs.copyFileSync(image, path.join(changed, 'source.png'));
    fs.copyFileSync(image, path.join(changed, 'source_480w.png'));
    const changedRecord = spawnSync(
      php,
      [
        '-r',
        "require $argv[1]; if(!voncms_record_generated_media_variants($argv[2].'/changed/source.png',[$argv[2].'/changed/source_480w.png'],$argv[2])) exit(2);",
        path.join(site, 'media_variants.php'),
        path.join(site, 'uploads'),
      ],
      { encoding: 'utf8' }
    );
    assert.equal(changedRecord.status, 0, changedRecord.stderr);
    fs.appendFileSync(path.join(changed, 'source_480w.png'), 'CHANGED AFTER REGISTRATION');
    for (const file of [
      'sync_media.php',
      'media_tools.php',
      'media_library_filter_helper.php',
      'cleanup_media_variant_rows.php',
      'delete_media.php',
    ])
      fs.copyFileSync(path.join(root, 'public/api', file), path.join(api, file));
    const pathProbe = path.join(api, 'qa-paths.php');
    fs.writeFileSync(
      pathProbe,
      `<?php
require __DIR__.'/../security.php';
require __DIR__.'/media_library_filter_helper.php';
require __DIR__.'/ImageProcessor.php';
require __DIR__.'/../core/media-storage/MediaOffloadService.php';
// Execute the actual destination-skip branch with a controlled link predicate.
// Real OS file-symlink creation requires privileges on Windows; this is not OS-link proof.
$processor=file_get_contents(__DIR__.'/ImageProcessor.php');
eval('namespace VariantLinkProbe; use \\GdImage; function is_link($path) { return str_ends_with($path,"source_480w.png"); } '.substr($processor,strpos($processor,'class ImageProcessor')));
$probeSource=__DIR__.'/../uploads/changed/source.png';
$probeVariant=__DIR__.'/../uploads/changed/source_480w.png';
$beforeHash=sha1_file($probeVariant);
$probe=new \\VariantLinkProbe\\ImageProcessor;
if($probe->generateResponsiveVariants($probeSource,[480])!==[] || sha1_file($probeVariant)!==$beforeHash) throw new RuntimeException('Variant file-link branch overwrote its destination');
$sync=file_get_contents(__DIR__.'/sync_media.php');
eval(substr($sync,strpos($sync,'function scanAndSync('),strpos($sync,"\ntry {",strpos($sync,'function scanAndSync('))-strpos($sync,'function scanAndSync(')));
$tools=file_get_contents(__DIR__.'/media_tools.php');
eval(substr($tools,strpos($tools,'function formatMediaToolBytes(')));
$review=[['path'=>'test.webp','size'=>12,'sizeFormatted'=>'0.01 KB','modified'=>'2026-10-30 00:00:00']];
$reviewToken=createMediaCleanupPreview($review);
if(!is_string($reviewToken) || ($reviewPayload=loadMediaCleanupPreview($reviewToken))===null || $reviewPayload['orphaned']!==$review) throw new RuntimeException('Ordinary media review did not round-trip');
$reviewPath=$reviewPayload['__path'];
$reviewPayload['orphaned'][0]['size']=[];
file_put_contents($reviewPath,json_encode($reviewPayload));
if(loadMediaCleanupPreview($reviewToken)!==null) throw new RuntimeException('Malformed media review admitted for deletion');
if(!is_file($probeSource)) throw new RuntimeException('Rejected media review touched an image');
// SQLite has no SHOW TABLES, which the media tools use to look for the media table.
class MediaToolsPdo extends PDO {
  public function query(string $query, ?int $fetchMode=null, mixed ...$args): PDOStatement|false {
    return parent::query($query==="SHOW TABLES LIKE 'media'" ? "SELECT name FROM sqlite_master WHERE name='media'" : $query);
  }
}
$pdo=new MediaToolsPdo('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
// As MySQL, the library ignores capitals and accents.
$plain=static fn($text)=>strtr(strtolower($text),['é'=>'e']);
$pdo->sqliteCreateCollation('LIBRARY',static fn($a,$b)=>strcmp($plain($a),$plain($b)));
$pdo->exec('CREATE TABLE media(id INTEGER PRIMARY KEY,filename TEXT,filepath TEXT COLLATE LIBRARY,filetype TEXT,filesize INT,uploaded_by INT,uploaded_at TEXT,created_at TEXT)');
$pdo->exec('CREATE TABLE posts(id INTEGER PRIMARY KEY,image_url TEXT,content TEXT)');
$pdo->exec('CREATE TABLE pages(id INTEGER PRIMARY KEY,content TEXT)');
$pdo->exec('CREATE TABLE settings(setting_value TEXT)');
$pdo->exec('CREATE TABLE users(avatar TEXT)');
$synced=$skipped=$skippedVariants=0; $errors=[];
$uploads=str_replace('\\\\','/',realpath(__DIR__.'/../uploads'));
foreach(['cafe','upper'] as $name) copy($probeSource,$uploads.'/'.$name.'.png');
$pdo->exec("INSERT INTO media(filepath) VALUES ('uploads/café.png'),('uploads/Upper.png')");
scanAndSync($uploads,$uploads,$pdo,['png','webp'],1,$synced,$skipped,$skippedVariants,$errors);
foreach($pdo->query('SELECT filepath FROM media')->fetchAll(PDO::FETCH_COLUMN) as $path) {
  if($argv[3]==='1' && str_contains($path,'linked/')) throw new RuntimeException('Sync indexed an outside image through a directory link');
}
if($synced<1 || $errors) throw new RuntimeException('Ordinary upload sync failed');
$listed=$pdo->query('SELECT filepath FROM media')->fetchAll(PDO::FETCH_COLUMN);
if(!in_array('uploads/cafe.png',$listed,true)) throw new RuntimeException('Sync skipped cafe.png because of café.png');
// Where the server itself ignores capitals, both names are one file and need one row.
if(in_array('uploads/upper.png',$listed,true)===is_file($uploads.'/Upper.png')) throw new RuntimeException('Sync did not follow the file system for upper.png');
$again=0; scanAndSync($uploads,$uploads,$pdo,['png','webp'],1,$again,$skipped,$skippedVariants,$errors);
if($again!==0) throw new RuntimeException('A second sync added rows');
$pdo->exec("INSERT INTO posts(image_url) VALUES ('/uploads/linked/outside.png')");
ob_start(); rebuildResponsiveVariants(); $response=json_decode(ob_get_clean(),true);
if(!$response['success']) throw new RuntimeException('Rebuild fixture failed');
if(count(glob($argv[1].'/*'))!==1) throw new RuntimeException('Rebuild wrote outside uploads through a directory link');
// Images of other websites are not missing files, also when their address contains /uploads/.
$_SERVER['HTTP_HOST']='news.example.test:8080';
$before=$response['stats'];
$pdo->exec("INSERT INTO posts(image_url) VALUES ('https://other.example.org/wp-content/uploads/a.jpg'),('//img.example.org/b.jpg'),('https://www.News.example.test/uploads/gone.jpg'),('/uploads/lost.jpg'),('images/plain.jpg')");
ob_start(); rebuildResponsiveVariants(); $response=json_decode(ob_get_clean(),true);
$added=[]; foreach(['external','errors','skipped'] as $key) $added[$key]=$response['stats'][$key]-($before[$key]??0);
if($added!==['external'=>2,'errors'=>2,'skipped'=>1]) throw new RuntimeException('Rebuild miscounted images: '.json_encode($added));
if(array_diff(['gone.jpg','lost.jpg'],$response['failed'])!==[] || in_array('wp-content/uploads/a.jpg',$response['failed'],true)) throw new RuntimeException('Rebuild did not name the missing files: '.json_encode($response['failed']));
// The CDN, the Domain URL and either spelling of a host are this site. A file that exists is not missing.
$own=['//news.example.test:8080','https://cdn.example.net/uploads','https://www.münchen.example'];
foreach([
  'https://cdn.example.net/uploads/gone.jpg'=>false,'https://news.example.test./uploads/gone.jpg'=>false,
  'https://other.example.org/uploads/a.jpg'=>true,'/uploads/lost.jpg'=>false,'https://münchen.example/uploads/a.jpg'=>false,
] + (function_exists('idn_to_ascii') ? ['https://xn--mnchen-3ya.example/uploads/a.jpg'=>false] : []) as $address=>$other)
  if(isOtherWebsiteImage($address,$own)!==$other) throw new RuntimeException('Wrong website for '.$address);
if(isOtherWebsiteImage('https://news.example.test/uploads/gone.jpg',['//','https://cdn.example.net'])) throw new RuntimeException('An unreadable host hid a missing file');
$settingsFile=dirname(__DIR__).'/data/site_settings.json';
$savedSettings=is_file($settingsFile)?file_get_contents($settingsFile):null;
if(!is_dir(dirname($settingsFile))) mkdir(dirname($settingsFile));
file_put_contents($settingsFile,json_encode(['domainUrl'=>'https://public.example.test','media'=>['storage'=>['cdnUrl'=>'https://cdn.example.net']]]));
copy($probeSource,$uploads.'/my photo.png');
$before=$response['stats'];
$pdo->exec("INSERT INTO posts(image_url) VALUES ('https://cdn.example.net/uploads/cdn-gone.jpg'),('https://public.example.test/uploads/domain-gone.jpg'),('/uploads/my%20photo.png')");
ob_start(); rebuildResponsiveVariants(); $response=json_decode(ob_get_clean(),true);
$added=[]; foreach(['external','errors','skipped'] as $key) $added[$key]=$response['stats'][$key]-$before[$key];
if($added!==['external'=>0,'errors'=>2,'skipped'=>1] || array_diff(['cdn-gone.jpg','domain-gone.jpg'],$response['failed'])!==[]) throw new RuntimeException('Rebuild hid a missing file of this site: '.json_encode([$added,$response['failed']]));
$savedSettings===null?unlink($settingsFile):file_put_contents($settingsFile,$savedSettings);
ob_start(); purgeResponsiveVariants(); $purge=json_decode(ob_get_clean(),true);
if(!$purge['success'] || ($argv[3]==='1' && $purge['stats']['failedCount']<1) || $purge['stats']['deletedCount']<1) throw new RuntimeException('Purge did not distinguish outside links from ordinary registered variants');
if(!is_file($argv[2].'/source_480w.png') || !is_file($argv[2].'/source.png')) throw new RuntimeException('Purge deleted an outside linked file');
if(!is_file(__DIR__.'/../uploads/changed/source_480w.png')) throw new RuntimeException('Purge deleted a variant whose content hash changed');
// WebP images get their small copies back. An animated one keeps its only version, so it stays animated.
$pdo->exec('DELETE FROM posts');
$picture=imagecreatetruecolor(1000,500); imagefilledrectangle($picture,0,0,500,500,0x3366cc);
foreach(['one','two'] as $name) imagewebp($picture,$uploads.'/'.$name.'.webp',80);
file_put_contents($uploads.'/moving.webp',base64_decode('UklGRkwFAABXRUJQVlA4WAoAAAACAAAAVwIAKwEAQU5JTQYAAAAAAAAAAABBTk1GjgIAAAAAAAAAAFcCACsBAGQAAAJWUDggdgIAAPBEAJ0BKlgCLAE+bTaaSaQjIqEgCACADYlpbuF2dgjgH2A/QCR99fRAfgAC7SD9JegJLIqymmyKsppsirKabIqymmyJITNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlM3NKZuaUzc0pm5pTNzSmbmlMvAAP7/KRb//8guWF1yNf//yA/5Af8gP/4/FpN6EkHbxKKFExoVNacOYZRRw/lvmm2JX604cwyijh/LfNNsSv1pw5TJQIAAAEFOTUaKAgAAAAAAAAAAVwIAKwEAZAAAAFZQOCByAgAA9EMAnQEqWAIsAT5tNJNJggAAANiWlu4XZ2COAfYD9AJH319EAC3SD64xxPMh4cTzIeHE8yHhxPMh4cTzIjUd+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfH9+HUTL/TL4/vw6iZf6ZfHoAAP7/n27//+QH/+QH/+QH/8gP//ELvZDMflzMUSO7fAyiRVGGZiiR3b4GUSKowzMUSO7fAyiRVGGZiiR3b4GUSKowzMUSO1AAAAA='));
file_put_contents($uploads.'/broken.webp',substr(file_get_contents($uploads.'/one.webp'),0,60));
$pdo->exec("INSERT INTO posts(image_url) VALUES ('/uploads/one.webp'),('/uploads/moving.webp'),('/uploads/broken.webp'),('/uploads/one.webp'),('/uploads/two.webp')");
$original=sha1_file($uploads.'/one.webp');
$faults=[];
// A picture with the name of a small copy is not one, even when its size fits too.
$own=imagecreatetruecolor(700,700); imagewebp($own,$uploads.'/one_768w.webp',80); $ownHash=sha1_file($uploads.'/one_768w.webp');
$fits=imagecreatetruecolor(480,240); imagewebp($fits,$uploads.'/two_480w.webp',80); $fitsHash=sha1_file($uploads.'/two_480w.webp');
ob_start(); rebuildResponsiveVariants(); $response=json_decode(ob_get_clean(),true);
if($response['stats']['processed']!==2 || $response['stats']['skipped']!==2 || $response['next']!==null) throw new RuntimeException('WebP rebuild: '.json_encode($response));
if((getimagesize($uploads.'/one_480w.webp')[0]??0)!==480 || !voncms_is_registered_generated_media_variant('two_768w.webp',$uploads.'/')) throw new RuntimeException('WebP copies were not made and registered');
if(is_file($uploads.'/moving_480w.webp') || sha1_file($uploads.'/one.webp')!==$original) throw new RuntimeException('Rebuild changed an original or stilled an animation');
if(sha1_file($uploads.'/one_768w.webp')!==$ownHash || voncms_is_registered_generated_media_variant('one_768w.webp',$uploads.'/')) throw new RuntimeException('Rebuild replaced a picture that is not a small copy');
if(sha1_file($uploads.'/two_480w.webp')!==$fitsHash || voncms_is_registered_generated_media_variant('two_480w.webp',$uploads.'/')) throw new RuntimeException('Rebuild replaced a picture that has the name and size of a small copy');
ob_start(); purgeResponsiveVariants(); ob_end_clean();
if(!is_file($uploads.'/two_480w.webp') || !is_file($uploads.'/one_768w.webp')) throw new RuntimeException('Delete Small Copies removed a picture that is not one');
if(is_file($uploads.'/one_480w.webp')) throw new RuntimeException('Delete Small Copies left its own copy');
ob_start(); rebuildResponsiveVariants(); ob_end_clean();
// VonCMS recognizes its own copies without a record, and says when it cannot save the record.
$record=voncms_get_generated_media_variant_registry_path($uploads.'/'); $recordLock=voncms_get_generated_media_variant_registry_lock_path($uploads.'/');
unlink($record); unlink($recordLock); mkdir($recordLock);
ob_start(); rebuildResponsiveVariants(); $response=json_decode(ob_get_clean(),true); rmdir($recordLock);
if($response['success']!==false || !str_contains($response['error'],'could not be saved')) throw new RuntimeException('Rebuild hid that the record was not saved: '.json_encode($response));
unset($GLOBALS['voncms_generated_media_variant_registry_cache']);
ob_start(); rebuildResponsiveVariants(); ob_end_clean();
if(!voncms_is_registered_generated_media_variant('one_480w.webp',$uploads.'/') || voncms_is_registered_generated_media_variant('two_480w.webp',$uploads.'/')) throw new RuntimeException('Rebuild did not tell its own copies apart');
// A file that something uses directly stays, also when it is exactly what Rebuild would write.
$run=function(string $tool) { ob_start(); $tool(); return json_decode(ob_get_clean(),true); };
$forget=function() use($record) { unlink($record); unset($GLOBALS['voncms_generated_media_variant_registry_cache']); };
$isCopy=fn($name)=>voncms_is_registered_generated_media_variant($name,$uploads.'/');
$uses=[
  "INSERT INTO posts(id,image_url) VALUES (900,'https://news.example.test/uploads/one_480w.webp')"=>'DELETE FROM posts WHERE id=900',
  "INSERT INTO posts(id,content) VALUES (900,'<img src=\\"/uploads/ONE_480w.webp\\">')"=>'DELETE FROM posts WHERE id=900',
  "INSERT INTO pages(content) VALUES ('<img src=\\"/uploads/one_480w.webp\\">')"=>'DELETE FROM pages',
  "INSERT INTO settings(setting_value) VALUES ('{\\"logo\\":\\"\\\\/uploads\\\\/one_480w.webp\\"}')"=>'DELETE FROM settings',
  "INSERT INTO users(avatar) VALUES ('/uploads/one_480w.webp')"=>'DELETE FROM users',
  "INSERT INTO media(id,filepath) VALUES (900,'uploads/one_480w.webp')"=>'DELETE FROM media WHERE id=900',
];
$deleteFile=file_get_contents(__DIR__.'/delete_media.php'); $from=strpos($deleteFile,'$generatedVariantRelativePaths = $isRegistered');
$deleteCopies=substr($deleteFile,$from,strpos($deleteFile,'$targetRelativePaths = array_values(')-$from);
foreach($uses as $use=>$undo) {
  $pdo->exec($use); $forget(); $run('rebuildResponsiveVariants');
  if($isCopy('one_480w.webp') || !$isCopy('one_960w.webp')) $faults[]='Rebuild claimed a file in use: '.$use;
  $run('purgeResponsiveVariants');
  if(!is_file($uploads.'/one_480w.webp')) $faults[]='Delete removed an unclaimed file in use: '.$use;
  $pdo->exec($undo); $forget(); $run('rebuildResponsiveVariants');
  if(!$isCopy('one_480w.webp')) $faults[]='an unused copy is not recognized';
  if(str_contains($use,'INTO media')) continue;
  // The same for a real copy that an article or setting links to later.
  $pdo->exec($use); $seen=$run('previewResponsiveVariants')['stats']; $gone=$run('purgeResponsiveVariants')['stats'];
  if(!is_file($uploads.'/one_480w.webp') || is_file($uploads.'/one_960w.webp')) $faults[]='Delete removed a copy in use: '.$use;
  if($seen['keptCount']!==1 || $gone['keptCount']!==1 || $gone['deletedCount']!==$seen['count']) $faults[]='kept copies are not counted: '.json_encode([$seen,$gone]);
  if(voncms_unused_media_paths($pdo,['one_480w.webp','one_960w.webp'])!==['one_960w.webp']) $faults[]='use is not recognized: '.$use;
  $cleanRelativePath='one.webp'; $uploadsDir=$uploads.'/'; $isRegisteredGeneratedVariant=false; $run('rebuildResponsiveVariants');
  eval($deleteCopies);
  if(($keptVariantCount??null)!==1) $faults[]='a copy that stays is not counted: '.json_encode($keptVariantCount??null);
  if($generatedVariantRelativePaths!==['one_960w.webp']) $faults[]='deleting the original takes a copy in use along: '.json_encode($generatedVariantRelativePaths);
  $pdo->exec($undo); $run('rebuildResponsiveVariants');
}
// The same file can be written in many ways: encoded, with a space, a quote, an accent or other capitals.
$name="Ali's \u{fc} & 5%_480w.webp"; $slash='/uploads/'; $put=$pdo->prepare('INSERT INTO posts(id,image_url,content) VALUES (900,?,?)');
$html=htmlspecialchars($slash.$name,ENT_QUOTES); $encoded=$slash.rawurlencode($name);
$ways=['encoded featured image'=>[$encoded.'?v=2',''],'featured image as written'=>[$slash.$name,''],'content as written'=>['','<img src="'.$slash.$name.'" alt="x">'],
  'content as HTML'=>['','<img src="'.$html.'">'],'encoded content'=>['','<img srcset="'.$encoded.' 480w, /uploads/x.webp 768w">'],'capitals'=>['','<img src="'.strtoupper($encoded).'">']];
foreach($ways as $way=>$values) { $put->execute($values); if(voncms_unused_media_paths($pdo,[$name])!==[]) $faults[]='not seen as used: '.$way; $pdo->exec('DELETE FROM posts WHERE id=900'); }
foreach(['settings(setting_value)'=>[json_encode(['a'=>['logo'=>$slash.$name]]),json_encode(['css'=>'<i style="background:url('.$encoded.')">']),$slash.$name,$encoded,json_encode($slash.$name),json_encode(['theme'=>json_encode(['logo'=>$slash.$name])]),json_encode([$slash.$name=>1])],'users(avatar)'=>[$slash.$name,$encoded],'pages(content)'=>['<img src="'.$html.'">']] as $place=>$values) foreach($values as $value) {
  $pdo->prepare("INSERT INTO $place VALUES (?)")->execute([$value]);
  if(voncms_unused_media_paths($pdo,[$name])!==[]) $faults[]='not seen as used: '.$place.' '.$value;
  $pdo->exec('DELETE FROM '.strstr($place,'(',true));
}
if(voncms_unused_media_paths($pdo,[$name])!==[$name]) $faults[]='an unused file is seen as used';
// Scan Files ignores capitals as well, because some disks do.
$pdo->exec("INSERT INTO posts(id,image_url) VALUES (900,'/uploads/ONE_480W.WEBP')"); $used=getReferencedUploadRelativePaths(); $pdo->exec('DELETE FROM posts WHERE id=900');
if(!isMediaPathReferenced('one_480w.webp',$used,[])) $faults[]='Scan Files offers a file in use because of its capitals';
$pdo->exec('ALTER TABLE pages RENAME TO pages_away'); $failed=$run('purgeResponsiveVariants'); $pdo->exec('ALTER TABLE pages_away RENAME TO pages');
if($failed['success']!==false || !is_file($uploads.'/one_480w.webp')) $faults[]='Delete went on without knowing what is in use';
// Clean Up takes only real copies out of the Gallery list.
$cleanUp=file_get_contents(__DIR__.'/cleanup_media_variant_rows.php'); $uploadsDir=$uploads.'/';
$rows=[['id'=>1,'filepath'=>'uploads/one.webp'],['id'=>2,'filepath'=>'uploads/one_480w.webp'],['id'=>3,'filepath'=>'uploads/two_480w.webp'],['id'=>4,'filepath'=>'uploads/one_320w.webp']];
eval(substr($cleanUp,$from=strpos($cleanUp,'  $variantIds = [];'),strpos($cleanUp,'  if (empty($variantIds))')-$from));
if($variantIds!==[2,4]) $faults[]='Clean Up picked '.json_encode($variantIds);
$pdo->exec("INSERT INTO posts(id,image_url) VALUES (900,'/uploads/one_480w.webp')");
eval(substr($cleanUp,$from,strpos($cleanUp,'  if (empty($variantIds))')-$from)); $pdo->exec('DELETE FROM posts WHERE id=900');
if($variantIds!==[4]) $faults[]='Clean Up took a picture in use out of the Gallery: '.json_encode($variantIds);
// A copy that cannot be written is reported, and the others are still made and recorded.
unlink($uploads.'/one_480w.webp'); mkdir($uploads.'/one_480w.webp');
ob_start(); rebuildResponsiveVariants(); $response=json_decode(ob_get_clean(),true); rmdir($uploads.'/one_480w.webp');
if($response['stats']['errors']!==1 || $response['failed']!==['one.webp']) $faults[]='a copy that was not written is hidden: '.json_encode($response['stats']);
ob_start(); rebuildResponsiveVariants(); ob_end_clean();
// Deleting an original takes its own copies along, not a picture that was placed over one.
$copy=file_get_contents($uploads.'/one_480w.webp'); copy($uploads.'/one_768w.webp',$uploads.'/one_480w.webp');
if(voncms_get_registered_generated_media_variants_for_source('one.webp',$uploads.'/')!==['one_960w.webp']) $faults[]='a replaced copy still counts as a copy';
file_put_contents($uploads.'/one_480w.webp',$copy);
if(voncms_get_registered_generated_media_variants_for_source('one.webp',$uploads.'/')!==['one_480w.webp','one_960w.webp']) $faults[]='a real copy is not listed';
// Where capitals do not matter, the record still uses the name on disk.
if(is_file($uploads.'/ONE.webp')) {
  $pdo->exec("INSERT INTO posts(image_url) VALUES ('/uploads/ONE.webp')"); ob_start(); rebuildResponsiveVariants(); ob_end_clean();
  if(voncms_get_registered_generated_media_variants_for_source('one.webp',$uploads.'/')!==['one_480w.webp','one_960w.webp']) $faults[]='the record uses other capitals than the file';
  $pdo->exec("DELETE FROM posts WHERE image_url='/uploads/ONE.webp'");
}
// A finished file takes the place of the old copy, so a stop halfway cannot leave half a copy.
link($uploads.'/two_768w.webp',$uploads.'/linked-copy.webp'); $linkedHash=sha1_file($uploads.'/linked-copy.webp');
// Its own copies follow a picture that was replaced by one of another shape, and an empty copy is filled.
$taller=imagecreatetruecolor(1000,800); imagewebp($taller,$uploads.'/two.webp',80); file_put_contents($uploads.'/one_480w.webp','');
clearstatcache(); ob_start(); rebuildResponsiveVariants(); ob_end_clean(); clearstatcache();
if((getimagesize($uploads.'/two_768w.webp')[1]??0)!==614) throw new RuntimeException('Rebuild kept the copy of a replaced picture');
if((@getimagesize($uploads.'/one_480w.webp')[0]??0)!==480) throw new RuntimeException('Rebuild kept an empty copy');
if(sha1_file($uploads.'/one_768w.webp')!==$ownHash) throw new RuntimeException('A second rebuild replaced a picture that is not a small copy');
if(sha1_file($uploads.'/linked-copy.webp')!==$linkedHash) $faults[]='a copy is written in place';
if(glob($uploads.'/*.tmp')) $faults[]='temporary files stay behind';
if($faults) throw new RuntimeException('Small copies: '.implode('; ',$faults));
// A long rebuild continues where it stopped, without missing or repeating an image.
$parts=[]; $after=0;
do { $_POST['after']=(string)$after; ob_start(); rebuildResponsiveVariants(0.0); $part=json_decode(ob_get_clean(),true); $parts[]=$part['stats']['processed']+$part['stats']['skipped']; $next=$part['next']; if($next!==null && $next<=$after) throw new RuntimeException('Rebuild did not advance'); $after=$next; } while($after!==null && count($parts)<9);
unset($_POST['after']);
if($parts!==[1,1,1,1,0]) throw new RuntimeException('Rebuild parts: '.json_encode($parts));
echo 'PASS changed-hash preservation and actual variant-skip branch (link predicate simulated), real SQLite/GD.';
if($argv[3]==='1') echo "\nPASS Sync/Rebuild/Purge OS directory-link containment.";
`
    );
    if (!linksAvailable)
      console.log(
        'WARN Media OS directory-link checks NOT_RUN: filesystem link creation unavailable.'
      );
    const pathRun = spawnSync(php, [pathProbe, outside, moved, linksAvailable ? '1' : '0'], {
      encoding: 'utf8',
    });
    assert.equal(pathRun.status, 0, pathRun.stderr || pathRun.stdout);
    console.log(pathRun.stdout);
    console.log(
      `PASS ${cases} actual PHP CGI multipart cases: root/subfolder, Flat/default/override, Unicode/special filenames, GD/WebP/variants, system assets, rejected content/extensions and DB-failure cleanup (auth/DB stubbed).`
    );
  } finally {
    assert.equal(path.dirname(fixture), path.resolve(os.tmpdir()));
    assert.ok(path.basename(fixture).startsWith('von-media-upload-'));
    fs.rmSync(fixture, { recursive: true, force: true });
  }
}
uploadChecks();
const compile = (source, fileName = 'fixture.ts') =>
  ts.transpileModule(source, {
    fileName,
    compilerOptions: {
      module: ts.ModuleKind.CommonJS,
      target: ts.ScriptTarget.ES2022,
      jsx: ts.JsxEmit.React,
    },
  }).outputText;

// Render the actual six JSX title nodes, not a reimplementation of their escaping.
let titleCount = 0;
for (const file of [
  'src/plugins/von-core/features/content/ContentManager.tsx',
  'src/plugins/von-core/features/settings/SettingsManager.tsx',
  'src/plugins/von-core/features/users/UserProfile.tsx',
  'src/plugins/von-core/features/public/components/Sidebar.tsx',
]) {
  const source = fs.readFileSync(path.join(root, file), 'utf8');
  const ast = ts.createSourceFile(file, source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
  function visit(node) {
    if (
      ts.isJsxElement(node) &&
      node.children.some(
        (child) =>
          ts.isJsxExpression(child) &&
          child.expression &&
          /^decodeEntities\((?:item|page|post)\.title\)$/.test(child.expression.getText(ast))
      )
    ) {
      const snippet = node.getText(ast);
      const context = {
        React,
        isCurrentPost: false,
        decodeEntities: (text) => text,
        item: { title: '<form><input name="password"></form>' },
        page: { title: '<iframe src="https://evil.test"></iframe>' },
        post: { title: '<img src=x onerror=alert(1)>' },
      };
      vm.runInNewContext(
        compile('globalThis.component = () => (' + snippet + ');', 'fixture.tsx'),
        context
      );
      const html = renderToStaticMarkup(React.createElement(context.component));
      assert(!/<(?:form|iframe|input|img)\b/i.test(html));
      assert(html.includes('&lt;'));
      titleCount++;
    }
    ts.forEachChild(node, visit);
  }
  visit(ast);
  assert(!/sanitizeHtml\((?:item|page|post)\.title\)/.test(source));
}
assert.equal(titleCount, 6);
console.log('PASS six actual title render nodes escape markup.');

async function browserChecks() {
  const deps = process.argv[3];
  if (!deps) {
    console.log('SKIP real DOM checks: supply browser dependency directory as third argument.');
    return;
  }
  const { chromium } = require(require.resolve('playwright', { paths: [deps] }));
  const storedProbe = spawnSync(
    php,
    [
      '-r',
      `require $argv[1] . '/public/api/content_embed_helper.php';
$cases = [
  '<a href="java&#x73;cript:alert(1)">Unsafe</a>',
  '<a href="javascript&#58;alert(1)">Unsafe</a>',
  '<a href="java&Tab;script&colon;alert(1)">Unsafe</a>',
  '<a href=java&#x73;cript:alert(1)>Unsafe</a>',
  '<a href="java&amp;#x73;cript:alert(1)">Literal entity</a>',
  '<a href="java&#x73;cript:alert(1)" href="https://example.test">Duplicate</a>',
  '<img src="data:text/html,bad" onerror="alert(1)">',
  '<svg><a xlink:href="java&#x73;cript:alert(1)">SVG URL</a></svg>',
  '<p>Before</p></div><a href="java&#x73;cript:alert(1)">Malformed</a>',
  '<a href="https://example.test/story?a=1&amp;b=2">Good</a>',
];
$good = array_pop($cases);
foreach (['svg', 'math'] as $foreign) {
  foreach (['script', 'style', 'xmp', 'noscript', 'title', 'textarea', 'noembed', 'noframes', 'plaintext'] as $rawTag) {
    $cases[] = '<' . $foreign . '><' . $rawTag . '><p><a href="java&#x73;cript:alert(1)">Link</a><img src=x onerror=alert(1)></p></' . $rawTag . '></' . $foreign . '>';
  }
}
$cases[] = '<!--><a href="java&#x73;cript:alert(1)">Comment</a><img src=x onerror=alert(1)>-->';
$cases[] = $good;
echo json_encode(array_map(static fn($html) => voncms_sanitize_content_attributes(voncms_sanitize_content_iframes($html)), $cases), JSON_THROW_ON_ERROR);`,
      root,
    ],
    { encoding: 'utf8' }
  );
  assert.equal(storedProbe.status, 0, storedProbe.stderr || storedProbe.stdout);
  const storedHtml = JSON.parse(storedProbe.stdout);
  const browser = await chromium.launch({ channel: 'chrome', headless: true });
  try {
    const page = await browser.newPage();
    await page.route('**/*', (route) => route.abort());
    await page.setContent('<!doctype html><html><body></body></html>');
    await page.addScriptTag({ path: path.join(root, 'node_modules/dompurify/dist/purify.min.js') });
    const code = compile(fs.readFileSync(path.join(root, 'src/utils/security.ts'), 'utf8'));
    const linkCode = compile(
      fs.readFileSync(path.join(root, 'src/components/editor/editorLinkUtils.ts'), 'utf8')
    );
    const textCode = compile(fs.readFileSync(path.join(root, 'src/utils/textUtils.ts'), 'utf8'));
    const pluginFile = 'src/plugins/von-core/features/plugins/registry.tsx';
    const pluginSource = fs.readFileSync(path.join(root, pluginFile), 'utf8');
    const pluginAst = ts.createSourceFile(
      pluginFile,
      pluginSource,
      ts.ScriptTarget.Latest,
      true,
      ts.ScriptKind.TSX
    );
    let pluginSanitizer;
    function findPluginSanitizer(node) {
      if (
        ts.isVariableDeclaration(node) &&
        node.name.getText(pluginAst) === 'sanitizeCustomPluginHtml'
      )
        pluginSanitizer = node.initializer.getText(pluginAst);
      ts.forEachChild(node, findPluginSanitizer);
    }
    findPluginSanitizer(pluginAst);
    assert(pluginSanitizer, 'Actual custom plugin sanitizer not found.');
    const pluginCode = compile('exports.sanitizeCustomPluginHtml = ' + pluginSanitizer + ';');
    const appOverlayCss = fs
      .readFileSync(path.join(root, 'src/index.css'), 'utf8')
      .match(/\.admin-modal-layer\s*\{[^}]*\}/)?.[0];
    assert(appOverlayCss, 'Actual application overlay CSS not found.');
    const result = await page.evaluate(
      ({ code, linkCode, textCode, pluginCode, appOverlayCss, storedHtml }) => {
        const links = {};
        new Function('exports', linkCode)(links);
        function load(code) {
          const exports = {};
          new Function('require', 'exports', code)(
            (name) =>
              name === 'dompurify'
                ? { __esModule: true, default: window.DOMPurify }
                : name.includes('editorLinkUtils')
                  ? links
                  : { BASE_PATH: '' },
            exports
          );
          return exports;
        }
        const security = load(code);
        const text = load(textCode);
        const plugin = {};
        new Function('exports', 'sanitizeHtml', 'normalizeSiteUrl', pluginCode)(
          plugin,
          security.sanitizeHtml,
          (href) => href
        );
        const bad = security.sanitizeHtml(
          '<form action="https://evil.test"><input name="password"><button>Send</button></form><iframe src="https://evil.test"></iframe><p>Keep article</p>'
        );
        const good = security.sanitizeHtml(
          '<iframe src="https://www.youtube.com/embed/abc"></iframe><a href="https://example.test" target="_blank" rel="sponsored">Link</a>'
        );
        const ad = security.sanitizeHtml(
          '<iframe src="https://ads.example.test/banner"></iframe>',
          { ADD_TAGS: ['iframe'], sandboxedAdContent: true }
        );
        const afterAd = security.sanitizeHtml(
          '<iframe src="https://ads.example.test/banner"></iframe>'
        );
        const decoded = text.decodeEntities(
          'Title &amp; &#x1F600; &lt;img src=x onerror=alert(1)&gt;'
        );
        const fixture = document.createElement('section');
        fixture.innerHTML =
          '<style>' +
          appOverlayCss +
          '</style><header id="css-outside">Outside article</header><article></article>';
        document.body.appendChild(fixture);
        const article = fixture.querySelector('article');
        const outside = fixture.querySelector('header');
        const cssCases = [
          '<style>#css-outside{display:none!important}</style>',
          '<StYlE media="all">@import url("https://evil.test/hide.css");#css-outside{display:none!important}</StYlE>',
          '<svg><style>#css-outside{display:none!important}</style></svg>',
          '<math><mtext><style>#css-outside{display:none!important}</style></mtext></math>',
          '<link rel="stylesheet" href="https://evil.test/hide.css">',
          '<div class="admin-modal-layer">Overlay</div>',
          '<div class="voncms-noscript">Global theme trigger</div>',
        ];
        const cssResults = cssCases.map((payload) => {
          article.innerHTML = security.sanitizeHtml('<p>Keep article</p>' + payload);
          return {
            activeStyles: article.querySelectorAll('style,link[rel="stylesheet"]').length,
            sourceClasses: article.querySelectorAll('[class]').length,
            outsideDisplay: getComputedStyle(outside).display,
            hasArticle: article.textContent.includes('Keep article'),
            fixedChildren: [...article.querySelectorAll('*')].filter(
              (element) => getComputedStyle(element).position === 'fixed'
            ).length,
          };
        });
        const formatting = security.sanitizeHtml(
          '<h2 id="section">Section</h2><a href="#section">Jump</a><p style="text-align: center">Aligned</p>' +
            '<img src="https://example.test/image.webp" alt="Photo" style="width:50%;margin-left:auto;margin-right:auto">' +
            '<table><tbody><tr><td colspan="2" style="text-align:right">Cell</td></tr></tbody></table>'
        );
        article.innerHTML = formatting;
        const safeFormatting = {
          anchor:
            article.querySelector('h2')?.id === 'section' &&
            article.querySelector('a')?.getAttribute('href') === '#section',
          alignment: article.querySelector('p')?.style.textAlign === 'center',
          image: article.querySelector('img')?.style.width === '50%',
          table:
            article.querySelector('td')?.colSpan === 2 &&
            article.querySelector('td')?.style.textAlign === 'right',
        };
        const pluginHtml = plugin.sanitizeCustomPluginHtml(
          '<p>Plugin</p><style>.plugin-card{color:red}</style><div class="plugin-card" id="plugin-card">Card</div>' +
            '<form><input name="password"></form><iframe src="https://evil.test"></iframe>'
        );
        const adStyles = security.sanitizeHtml(
          '<p>Ad</p><style>.ad-card{color:red}</style><div class="ad-card">Ad</div>',
          {
            FORCE_BODY: true,
            sandboxedAdContent: true,
          }
        );
        const afterExceptions = security.sanitizeHtml(
          '<p>Article</p><style>body{display:none}</style><div class="admin-modal-layer">Body</div>'
        );
        // Parse the actual PHP output with Chrome's HTML parser, without DOMPurify.
        const storedResults = storedHtml.map((html) => {
          const parsed = document.createElement('div');
          parsed.innerHTML = html;
          const attributes = [...parsed.querySelectorAll('*')].flatMap((node) =>
            [...node.attributes].map((attribute) => ({
              name: attribute.name,
              value: attribute.value,
            }))
          );
          return {
            active: attributes.some(
              ({ name, value }) =>
                /^on/i.test(name) ||
                (['href', 'src', 'xlink:href'].includes(name) &&
                  // eslint-disable-next-line no-control-regex -- Model browser URL whitespace normalization in the hostile-payload check.
                  /^(?:javascript|vbscript|data):/i.test(value.replace(/[\x00-\x20]/g, '')))
            ),
            href: parsed.querySelector('a')?.getAttribute('href'),
          };
        });
        fixture.remove();
        return {
          bad,
          good,
          ad,
          afterAd,
          decoded,
          cssResults,
          safeFormatting,
          pluginHtml,
          adStyles,
          afterExceptions,
          storedResults,
        };
      },
      { code, linkCode, textCode, pluginCode, appOverlayCss, storedHtml }
    );
    assert(!/<(?:form|input|button|iframe)\b/i.test(result.bad));
    assert(result.bad.includes('Keep article'));
    assert(
      result.good.includes('youtube.com/embed/abc') &&
        result.good.includes('allowfullscreen') &&
        result.good.includes('noopener noreferrer sponsored')
    );
    assert(result.ad.includes('ads.example.test') && !result.afterAd.includes('<iframe'));
    assert.equal(result.decoded, 'Title & 😀 <img src=x onerror=alert(1)>');
    result.cssResults.forEach((entry, index) => {
      assert.equal(entry.activeStyles, 0, 'Article stylesheet survived CSS case ' + index);
      assert.equal(entry.sourceClasses, 0, 'Article application class survived CSS case ' + index);
      assert.notEqual(entry.outsideDisplay, 'none', 'Article CSS hid outside UI in case ' + index);
      assert.equal(
        entry.fixedChildren,
        0,
        'Article activated application overlay in case ' + index
      );
      assert(entry.hasArticle, 'Article text lost in CSS case ' + index);
    });
    assert(
      Object.values(result.safeFormatting).every(Boolean),
      'Ordinary article formatting or anchors regressed.'
    );
    assert(
      result.pluginHtml.includes('<style>') && result.pluginHtml.includes('class="plugin-card"')
    );
    assert(
      !/<(?:form|input|iframe)\b/i.test(result.pluginHtml),
      'Trusted plugin styles loosened form/iframe policy.'
    );
    assert(result.adStyles.includes('<style>') && result.adStyles.includes('class="ad-card"'));
    assert(
      !/<style\b|class=/i.test(result.afterExceptions),
      'Trusted stylesheet exception leaked into ordinary article.'
    );
    assert.deepEqual(
      result.storedResults
        .map((entry, index) => ({ ...entry, index }))
        .filter((entry) => entry.active),
      [],
      'PHP-sanitized URL/event attributes became active when parsed by Chrome.'
    );
    assert.equal(
      result.storedResults.at(-1).href,
      'https://example.test/story?a=1&b=2',
      'PHP attribute filtering changed an ordinary HTTPS link.'
    );
    console.log(
      `PASS ${result.storedResults.length} PHP-stored HTML cases remain safe under Chrome HTML parsing without DOMPurify.`
    );
    console.log(
      'PASS real DOM sanitizer: seven CSS/import variants cannot hide outside UI or activate application overlays; article formatting/anchors, trusted plugin styles, isolated ads and form/iframe policies remain intact.'
    );
  } finally {
    await browser.close();
  }
}
browserChecks().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
