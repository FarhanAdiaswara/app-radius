<?php

namespace App\Services;

class VoucherTemplatePresets
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public static function all(): array
    {
        return [
            self::defaultTemplate(),
            self::thermalTemplate(),
            self::smallTemplate(),
        ];
    }

    public static function bySlug(string $slug): ?array
    {
        foreach (self::all() as $preset) {
            if ($preset['slug'] === $slug) {
                return $preset;
            }
        }

        return null;
    }

    /**
     * Verbatim Mikhmon voucher/template.php (190px width, 2px margin, native table spacing -> exact 25 vouchers per A4 landscape).
     *
     * @return array<string, mixed>
     */
    public static function defaultTemplate(): array
    {
        return [
            'name' => 'Default (Mikhmon Exact)',
            'slug' => 'default',
            'type' => 'default',
            'is_default' => true,
            'is_system' => true,
            'css_content' => <<<'CSS'
.qrcode {
    height: 60px;
    width: 60px;
    margin-top: 0px;
}
.qrcode svg,
.qrcode img {
    height: 60px;
    width: 60px;
    display: block;
}
.voucher-info {
    text-align: center;
    font-size: 7px;
    font-weight: bold;
    color: #111;
    padding: 2px;
}
.validity-info {
    font-size: 7px;
    font-weight: bold;
    color: #000;
    padding: 2px 2px 0 2px;
    line-height: 1.2;
    text-align: right;
}
.footer-text {
    text-align: left;
    color: #fff;
    font-size: 8px;
    font-weight: bold;
    padding: 2.5px;
}
CSS,
            'html_content' => <<<'HTML'
<table style="display:inline-block; border-collapse:collapse; border:1px solid #000; margin:2px; width:190px; overflow:hidden; position:relative; background:#fff;">
    <tbody>
        <tr>
            <td style="color:#666;" valign="top">
                <table style="width:100%;">
                    <tr>
                        <td style="width:75px;">
                            <div style="position:relative; z-index:-1; padding:0; float:left;">
                                <div style="position:absolute; top:0; margin-top:-100px; width:0; height:0; border-top:230px solid transparent; border-left:50px solid transparent; border-right:140px solid #DCDCDC;"></div>
                            </div>
                            {{#if_logo}}<img style="margin:5px 0 0 5px;" width="85" height="20" src="{{logo}}" alt="logo">{{/if_logo}}
                            {{#if_no_logo}}<div style="margin:5px 0 0 5px; font-size:9px; font-weight:bold; color:#000; white-space:nowrap;">{{hotspot_name}}</div>{{/if_no_logo}}
                        </td>
                        <td style="width:115px;">
                            <div style="text-align:right; font-weight:bold; font-family:Tahoma; font-size:20px; padding-left:17px; color:{{price_color}};">
                                <small style="font-size:10px; margin-left:-17px; position:absolute;">{{currency}}</small>{{price_number}}
                            </div>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>

        <tr>
            <td style="color:#666;" valign="top">
                <table style="width:100%; border-collapse:collapse;">
                    <tr>
                        <td style="width:95px;" valign="top">
                            {{#if_vc}}
                                <div style="padding:0; border-bottom:1px solid {{price_color}}; text-align:center; font-weight:bold; font-size:10px;">VOUCHER</div>
                                <div style="padding:0; border-bottom:1px solid {{price_color}}; text-align:center; font-weight:bold; font-size:14px; color:#000;">
                                    {{username}}
                                </div>
                            {{/if_vc}}
                            {{#if_up}}
                                <div style="padding:0; border-bottom:1px solid {{price_color}}; text-align:center; font-weight:bold; font-size:9px;">USER / PASS</div>
                                <div style="padding:0; border-bottom:1px solid {{price_color}}; text-align:center; font-weight:bold; font-size:11px; color:#000;">
                                    {{username}} / {{password}}
                                </div>
                            {{/if_up}}

                            <div class="voucher-info">
                                Hubungkan ke wifi <br> {{hotspot_name}} <br>
                                Buka browser ketik: {{dns_name}}
                            </div>
                        </td>

                        <td style="width:100px; text-align:right; vertical-align:top;">
                            <div class="validity-info">{{validity_label}}</div>
                            {{#if_qr}}
                            <div style="text-align:right; padding-right:0px; margin-top:5px;">
                                <div class="qrcode" style="display:inline-block; margin-right:8px;">{{qrcode}}</div>
                            </div>
                            {{/if_qr}}
                        </td>
                    </tr>

                    <tr>
                        <td colspan="2" style="background:{{price_color}}; color:#666; padding:0;" valign="top">
                            <div class="footer-text">
                                <b>Perhatikan angkanya</b> [{{num}}]
                            </div>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </tbody>
</table>
HTML,
        ];
    }

    /**
     * Verbatim Mikhmon voucher/template-thermal.php.
     *
     * @return array<string, mixed>
     */
    public static function thermalTemplate(): array
    {
        return [
            'name' => 'Thermal (Mikhmon Exact)',
            'slug' => 'thermal',
            'type' => 'thermal',
            'is_default' => false,
            'is_system' => true,
            'css_content' => <<<'CSS'
.qrcode {
    height: 100px;
    width: 100px;
}
.qrcode svg,
.qrcode img {
    height: 100px;
    width: 100px;
    display: block;
}
CSS,
            'html_content' => <<<'HTML'
<table class="voucher" style="width: 180px;">
  <tbody>
    <tr>
      <td style="text-align: center; font-size: 14px; font-weight:bold;">{{hotspot_name}}</td>
    </tr>
    <tr>
      <td style="text-align: center; font-size: 14px; font-weight:bold; border-bottom: 1px black solid;">{{#if_logo}}<img src="{{logo}}" alt="logo" style="height:30px;border:0;"><br>{{/if_logo}}{{date}}</td>
    </tr>
    <tr>
      <td>
        <table style="text-align: center; width: 170px; font-size: 12px;">
          <tbody>
            <tr>
              <td>
                <table style="width:100%;">
                  {{#if_vc}}
                  <tr>
                    <td style="font-size: 12px;">Kode Voucher</td>
                  </tr>
                  <tr>
                    <td style="width:100%; border: 1px solid black; font-weight:bold; font-size:16px;">{{username}}</td>
                  </tr>
                  {{/if_vc}}
                  {{#if_up}}
                  <tr>
                    <td style="width: 50%">Username</td>
                    <td>Password</td>
                  </tr>
                  <tr style="font-size: 14px;">
                    <td style="border: 1px solid black; font-weight:bold;">{{username}}</td>
                    <td style="border: 1px solid black; font-weight:bold;">{{password}}</td>
                  </tr>
                  {{/if_up}}
                </table>
              </td>
            </tr>
            {{#if_qr}}
            <tr>
              <td colspan="2">{{qrcode}}</td>
            </tr>
            {{/if_qr}}
            <tr>
              <td colspan="2" style="border-top: 1px solid black; font-weight:bold; font-size:16px">{{validity}} {{timelimit}} {{datalimit}} {{price}}</td>
            </tr>
            <tr>
              <td colspan="2" style="font-weight:bold; font-size:12px">Login: http://{{dns_name}}</td>
            </tr>
          </tbody>
        </table>
      </td>
    </tr>
  </tbody>
</table>
HTML,
        ];
    }

    /**
     * Verbatim Mikhmon voucher/template-small.php.
     *
     * @return array<string, mixed>
     */
    public static function smallTemplate(): array
    {
        return [
            'name' => 'Small (Mikhmon Exact)',
            'slug' => 'small',
            'type' => 'small',
            'is_default' => false,
            'is_system' => true,
            'css_content' => '',
            'html_content' => <<<'HTML'
<table class="voucher" style="width: 160px;">
  <tbody>
    <tr>
      <td style="text-align: left; font-size: 14px; font-weight:bold; border-bottom: 1px black solid;">{{hotspot_name}}<span id="num"> [{{num}}]</span></td>
    </tr>
    <tr>
      <td>
        <table style="text-align: center; width: 150px;">
          <tbody>
            <tr style="color: black; font-size: 11px;">
              <td>
                <table style="width:100%;">
                  {{#if_vc}}
                  <tr>
                    <td>Kode Voucher</td>
                  </tr>
                  <tr style="color: black; font-size: 14px;">
                    <td style="width:100%; border: 1px solid black; font-weight:bold;">{{username}}</td>
                  </tr>
                  <tr>
                    <td colspan="2" style="border: 1px solid black; font-weight:bold;">{{validity}} {{timelimit}} {{datalimit}} {{price}}</td>
                  </tr>
                  {{/if_vc}}
                  {{#if_up}}
                  <tr>
                    <td style="width: 50%">Username</td>
                    <td>Password</td>
                  </tr>
                  <tr style="color: black; font-size: 14px;">
                    <td style="border: 1px solid black; font-weight:bold;">{{username}}</td>
                    <td style="border: 1px solid black; font-weight:bold;">{{password}}</td>
                  </tr>
                  <tr>
                    <td colspan="2" style="border: 1px solid black; font-weight:bold;">{{validity}} {{timelimit}} {{datalimit}} {{price}}</td>
                  </tr>
                  {{/if_up}}
                </table>
              </td>
            </tr>
          </tbody>
        </table>
      </td>
    </tr>
  </tbody>
</table>
HTML,
        ];
    }
}
