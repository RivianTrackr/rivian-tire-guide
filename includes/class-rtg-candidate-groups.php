<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Which discovered listings are the same tire.
 *
 * The candidates table holds one row per listing, because price, stock and
 * link belong to a listing. A person reviews tires, and a tire sold by two
 * retailers was two rows to read and two decisions to make: 350 listings
 * waiting for review turned out to be about 230 tires. This class decides
 * which rows are one tire, and nothing else: no database, so the rules can
 * be tested on their own (tests/contract/candidate-groups.php).
 *
 * The rules lean toward keeping rows apart. An extra row costs a click; two
 * different tires in one row would hide a find.
 *
 * @since 2.25.0
 */
class RTG_Candidate_Groups {

    /**
     * Put listings of one tire together.
     *
     * Brand, size and load index must be equal, and a speed rating or load
     * range given on both sides must agree: V and Y versions of one tire are
     * separate guide entries. A blank is silent, not a contradiction.
     *
     * @param array[] $rows Candidate rows.
     * @return array[] List of groups, each a list of rows with the listing to
     *                 act on first. Groups keep the order they first appear in.
     */
    public static function group( $rows ) {
        $order   = array();
        $buckets = array();

        foreach ( array_values( (array) $rows ) as $position => $row ) {
            $key = implode( '|', array(
                RTG_Tire_Qualifier::normalize_brand( $row['brand'] ?? '' ),
                RTG_Tire_Qualifier::normalize_size( $row['size'] ?? '' ),
                intval( $row['load_index'] ?? '' ),
            ) );

            $order[ self::row_id( $row ) ] = $position;
            $buckets[ $key ][]             = $row;
        }

        $groups = array();
        foreach ( $buckets as $bucket ) {
            foreach ( self::group_bucket( $bucket ) as $group ) {
                $groups[] = $group;
            }
        }

        // Read each group's place before sorting inside it, so the caller's
        // order (newest first) survives.
        usort( $groups, function ( $a, $b ) use ( $order ) {
            return self::first_position( $a, $order ) <=> self::first_position( $b, $order );
        } );

        return array_map( array( __CLASS__, 'sort_listings' ), $groups );
    }

    /**
     * @param array[] $bucket Rows sharing brand, size and load index.
     * @return array[] Groups of rows.
     */
    private static function group_bucket( $bucket ) {
        // Fullest rows first, so a row missing a rating joins a group that
        // has one instead of starting its own.
        usort( $bucket, function ( $a, $b ) {
            return array( self::known( $b ), self::row_id( $a ) ) <=> array( self::known( $a ), self::row_id( $b ) );
        } );

        $groups = array();
        foreach ( $bucket as $row ) {
            $fits = array();
            foreach ( $groups as $index => $group ) {
                if ( self::model_key( $group[0]['model'] ?? '' ) === self::model_key( $row['model'] ?? '' )
                    && ! self::ratings_conflict( $group, array( $row ) ) ) {
                    $fits[] = $index;
                }
            }

            // A blank that could belong to two versions belongs to neither.
            if ( 1 === count( $fits ) ) {
                $groups[ $fits[0] ][] = $row;
            } else {
                $groups[] = array( $row );
            }
        }

        return self::merge_coded_names( $groups );
    }

    /**
     * Join groups whose names differ only by the maker's pattern code.
     *
     * One retailer sells the "Road Venture RT", another the "Road Venture
     * RT51". Only across retailers, because one store giving two names means
     * two tires, and only when each has a single partner.
     *
     * @param array[] $groups Groups from one bucket.
     * @return array[] Groups.
     */
    private static function merge_coded_names( $groups ) {
        $partners = array();
        foreach ( $groups as $a => $left ) {
            foreach ( $groups as $b => $right ) {
                if ( $a !== $b
                    && self::same_but_for_code( $left[0]['model'] ?? '', $right[0]['model'] ?? '' )
                    && ! array_intersect( self::retailers( $left ), self::retailers( $right ) )
                    && ! self::ratings_conflict( $left, $right ) ) {
                    $partners[ $a ][] = $b;
                }
            }
        }

        foreach ( $partners as $a => $found ) {
            $b = $found[0];
            if ( $a < $b && 1 === count( $found ) && 1 === count( $partners[ $b ] ) ) {
                $groups[ $a ] = array_merge( $groups[ $a ], $groups[ $b ] );
                unset( $groups[ $b ] );
            }
        }

        return array_values( $groups );
    }

    /**
     * A model name with the differences between retailers taken out.
     *
     * "T/A+" and "T/A Plus" are one name, and different from "T/A", so the
     * plus is spelled out before punctuation goes. "(RF12)" and "G018" are
     * the maker's pattern codes, "All Terrain" after an A/T name repeats it.
     *
     * @param string $model Model as the retailer writes it.
     * @return string Letters and digits only.
     */
    public static function model_key( $model ) {
        $model = strtolower( trim( (string) $model ) );
        $model = preg_replace( '/\(\s*[a-z]{0,2}\d{2,4}[a-z]?\s*\)/', ' ', $model );
        $model = preg_replace( '/\s+g0\d{2}\b/', ' ', $model );
        $model = preg_replace( '#(\b[ar]/?t\b.*?)\s+all[ -]terrain\s*$#', '$1', $model );
        $model = str_replace( '+', ' plus ', $model );

        return preg_replace( '/[^a-z0-9]/', '', $model );
    }

    /**
     * @param string $a Model name.
     * @param string $b Model name.
     * @return bool Whether one is the other plus a pattern code. A single
     *              digit is a new generation ("A/T" and "A/T 2"), not a code.
     */
    public static function same_but_for_code( $a, $b ) {
        $a = self::model_key( $a );
        $b = self::model_key( $b );

        if ( strlen( $a ) > strlen( $b ) ) {
            list( $a, $b ) = array( $b, $a );
        }

        return strlen( $a ) >= 6
            && 0 === strpos( $b, $a )
            && 1 === preg_match( '/^[a-z]{0,2}\d{2,3}[a-z]?$/', substr( $b, strlen( $a ) ) );
    }

    /**
     * The listing to act on first: in stock, then the preferred retailer,
     * then the lowest price.
     *
     * @param array[] $group Rows for one tire.
     * @return array[] The same rows, sorted.
     */
    private static function sort_listings( $group ) {
        usort( $group, function ( $a, $b ) {
            return self::rank( $a ) <=> self::rank( $b );
        } );

        return $group;
    }

    /**
     * @param array $row Candidate row.
     * @return array Sort key, best listing lowest.
     */
    private static function rank( $row ) {
        $price = floatval( $row['price'] ?? 0 );

        return array(
            RTG_Candidates::is_out_of_stock( $row['availability'] ?? '' ) ? 1 : 0,
            false === stripos( (string) ( $row['advertiser_name'] ?? '' ), RTG_Link_Sync::PREFERRED ) ? 1 : 0,
            $price > 0 ? $price : PHP_INT_MAX,
            self::row_id( $row ),
        );
    }

    /**
     * @param array[] $left  Rows for one tire.
     * @param array[] $right Rows for another.
     * @return bool Whether both give a speed rating or load range, and differ.
     */
    private static function ratings_conflict( $left, $right ) {
        foreach ( array( 'speed_rating', 'load_range' ) as $field ) {
            $a = self::value( $left, $field );
            $b = self::value( $right, $field );
            if ( '' !== $a && '' !== $b && $a !== $b ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first value any listing gives for a field.
     *
     * @param array[] $group Rows for one tire.
     * @param string  $field Column.
     * @return string Value, upper case, or ''.
     */
    public static function value( $group, $field ) {
        foreach ( $group as $row ) {
            $value = strtoupper( trim( (string) ( $row[ $field ] ?? '' ) ) );
            if ( '' !== $value ) {
                return $value;
            }
        }

        return '';
    }

    /**
     * @param array $row Candidate row.
     * @return int How many of the two optional ratings it gives.
     */
    private static function known( $row ) {
        return ( '' !== trim( (string) ( $row['speed_rating'] ?? '' ) ) ? 1 : 0 )
            + ( '' !== trim( (string) ( $row['load_range'] ?? '' ) ) ? 1 : 0 );
    }

    /**
     * @param array[] $group Rows for one tire.
     * @return string[] Retailer names.
     */
    private static function retailers( $group ) {
        return array_unique( array_map( function ( $row ) {
            return strtolower( (string) ( $row['advertiser_name'] ?? '' ) );
        }, $group ) );
    }

    /**
     * @param array $row Candidate row.
     * @return int Row ID.
     */
    private static function row_id( $row ) {
        return intval( $row['id'] ?? 0 );
    }

    /**
     * @param array[] $group Rows for one tire.
     * @param int[]   $order Row ID => position in the caller's list.
     * @return int Earliest position any of its rows holds.
     */
    private static function first_position( $group, $order ) {
        $positions = array();
        foreach ( $group as $row ) {
            $positions[] = $order[ self::row_id( $row ) ];
        }

        return min( $positions );
    }
}
