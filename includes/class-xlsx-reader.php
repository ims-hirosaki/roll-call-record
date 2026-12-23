<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 最小限の xlsx / xlsm リーダー（外部ライブラリ不要）。
 * マクロは読まず、数式セルは Excel が最後に計算した値を返す。
 */
class TENREC_XLSX_Reader {

    const MAX_FILE_SIZE  = 20971520;  // 20MB
    const MAX_ENTRY_SIZE = 52428800;  // 展開後 1 ファイルあたり 50MB

    const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** @var ZipArchive */
    private $zip;
    /** @var array [ シート名 => zip 内のパス ] */
    private $sheets = array();
    /** @var string[] */
    private $shared = array();

    /**
     * @throws RuntimeException 読み込めないとき
     */
    public function __construct( $path ) {
        if ( ! class_exists( 'ZipArchive' ) ) {
            throw new RuntimeException( 'サーバーで ZipArchive が使えないため、Excel を読み込めません。' );
        }
        $size = (int) @filesize( $path );
        if ( $size <= 0 || $size > self::MAX_FILE_SIZE ) {
            throw new RuntimeException( 'Excel ファイルのサイズが不正です（20MB 以下にしてください）。' );
        }
        $this->zip = new ZipArchive();
        if ( true !== $this->zip->open( $path ) ) {
            throw new RuntimeException( 'Excel ファイルを開けません。.xlsx または .xlsm を選択してください。' );
        }
        $this->load_sheet_list();
        $this->load_shared_strings();
    }

    /** @return string[] シート名（ブック内の並び順） */
    public function sheet_names() {
        return array_map( 'strval', array_keys( $this->sheets ) );
    }

    /**
     * @return array [ 行番号 => [ 列記号 => 値 ] ]（空セルは含まない。日付・時刻はシリアル値）
     */
    public function rows( $sheet_name ) {
        if ( ! isset( $this->sheets[ $sheet_name ] ) ) {
            return array();
        }
        $sx = $this->xml( $this->sheets[ $sheet_name ] );
        if ( ! $sx || ! isset( $sx->sheetData ) ) {
            throw new RuntimeException( 'シート「' . $sheet_name . '」を読み込めません。' );
        }
        $rows = array();
        foreach ( $sx->sheetData->row as $row ) {
            foreach ( $row->c as $c ) {
                if ( ! preg_match( '/^([A-Z]+)(\d+)$/', (string) $c['r'], $m ) ) {
                    continue;
                }
                $value = $this->cell_value( $c );
                if ( null !== $value && '' !== $value ) {
                    $rows[ (int) $m[2] ][ $m[1] ] = $value;
                }
            }
        }
        ksort( $rows );
        return $rows;
    }

    private function xml( $name ) {
        $stat = $this->zip->statName( $name );
        if ( ! $stat ) {
            return null;
        }
        if ( $stat['size'] > self::MAX_ENTRY_SIZE ) {
            throw new RuntimeException( 'Excel の内容が大きすぎます。' );
        }
        $prev = libxml_use_internal_errors( true );
        $sx   = simplexml_load_string( $this->zip->getFromName( $name ), 'SimpleXMLElement', LIBXML_NONET );
        libxml_clear_errors();
        libxml_use_internal_errors( $prev );
        return false === $sx ? null : $sx;
    }

    private function load_sheet_list() {
        $wb   = $this->xml( 'xl/workbook.xml' );
        $rels = $this->xml( 'xl/_rels/workbook.xml.rels' );
        if ( ! $wb || ! $rels ) {
            throw new RuntimeException( 'Excel の構造を読み取れません。' );
        }
        $targets = array();
        foreach ( $rels->Relationship as $rel ) {
            $target = (string) $rel['Target'];
            $targets[ (string) $rel['Id'] ] = 0 === strpos( $target, '/' ) ? ltrim( $target, '/' ) : 'xl/' . $target;
        }
        foreach ( $wb->sheets->sheet as $sheet ) {
            $rid = (string) $sheet->attributes( self::NS_REL )['id'];
            if ( isset( $targets[ $rid ] ) ) {
                $this->sheets[ (string) $sheet['name'] ] = $targets[ $rid ];
            }
        }
    }

    private function load_shared_strings() {
        $sx = $this->xml( 'xl/sharedStrings.xml' );
        if ( ! $sx ) {
            return;
        }
        foreach ( $sx->si as $si ) {
            $this->shared[] = self::rich_text( $si );
        }
    }

    /** 書式付き文字列（r/t）を連結する。ふりがな（rPh）は含めない */
    private static function rich_text( $node ) {
        $text = isset( $node->t ) ? (string) $node->t : '';
        foreach ( $node->r as $run ) {
            $text .= (string) $run->t;
        }
        return $text;
    }

    private function cell_value( $c ) {
        $type = (string) $c['t'];
        if ( 'inlineStr' === $type ) {
            return self::rich_text( $c->is );
        }
        if ( ! isset( $c->v ) || 'e' === $type ) {
            return null;
        }
        $v = (string) $c->v;
        if ( 's' === $type ) {
            return isset( $this->shared[ (int) $v ] ) ? $this->shared[ (int) $v ] : null;
        }
        if ( 'str' === $type ) {
            return $v;
        }
        return is_numeric( $v ) ? $v + 0 : $v;
    }
}
